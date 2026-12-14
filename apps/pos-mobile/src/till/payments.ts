import {
    format,
    instant,
    money,
    type FeeRule,
    type MethodPriceRule,
    type TenderKind,
} from '@pos/core';
import { t, type MessageKey } from '../i18n';

/**
 * The payment methods a till offers and the rules in force for them, from
 * the synced rows alone (ADR 0019, ADR 0025 section 6). A rule's start is
 * compared with the till's clock, so a rule scheduled ahead starts on time
 * offline. Pure, so it is tested on Node.
 */
export type PaymentMethodRow = {
    id: string;
    key: string | null;
    name: string | null;
    enabled: number | null;
    /** JSON array of ISO codes, in the business's order. */
    currencies: string | null;
    /** 1 when the method asks for a reference (PAY-10); null if not synced yet. */
    needs_reference: number | null;
    position: number | null;
};

export type MethodPriceRow = {
    payment_method_id: string;
    currency: string;
    type: string;
    percent: string;
    fixed_minor: number;
    effective_at: string;
    seq: number;
};

export type FeeRuleRow = {
    payment_method_id: string;
    currency: string;
    percent: string;
    fixed_minor: number;
    business_bears_imtt: number | null;
    effective_at: string;
    seq: number;
};

export type ImttRateRow = {
    currency: string;
    rate_percent: string;
    /** First Harare day in force, YYYY-MM-DD. */
    effective_from: string;
};

export type TillMethod = {
    id: string;
    /** A built-in method's key; null for the business's own. */
    key: string | null;
    /** The business's own name for a custom method. */
    name: string | null;
    kind: TenderKind;
    currencies: string[];
    /** The method's setting: ask for a transaction ID, slip or transfer reference (PAY-10). */
    needsReference: boolean;
};

/**
 * Account and store credit name a customer. Store credit is offered when
 * the cart has a customer and the TillWallet flag is on (ADR 0032); the
 * account when the customer has credit turned on, the TillCredit flag is
 * on and the cashier may sell on account (ADR 0033), in the account's one
 * currency only.
 */
const NEEDS_CUSTOMER = new Set(['account', 'store_credit']);

/** Cash, EcoCash, Card and Bank transfer lead; the rest follow in the business's order. */
const FIRST = ['cash', 'ecocash', 'card', 'bank_transfer'];

function rank(key: string | null): number {
    const at = FIRST.indexOf(key ?? '');

    return at === -1 ? FIRST.length : at;
}

export function tillMethods(
    rows: readonly PaymentMethodRow[],
    accepted: readonly string[],
    customer: { wallet: boolean; account?: string | null } = { wallet: false },
): TillMethod[] {
    const account = customer.account ?? null;

    return rows
        .filter(
            (row) =>
                row.enabled === 1 &&
                (!NEEDS_CUSTOMER.has(row.key ?? '') ||
                    (row.key === 'store_credit' && customer.wallet) ||
                    (row.key === 'account' && account !== null)),
        )
        .map((row) => ({
            row,
            method: {
                id: row.id,
                key: row.key,
                name: row.name,
                kind: (row.key === 'cash'
                    ? 'cash'
                    : row.key === 'store_credit'
                      ? 'wallet'
                      : row.key === 'account'
                        ? 'account'
                        : 'electronic') as TenderKind,
                currencies: parseCodes(row.currencies).filter(
                    (code) =>
                        accepted.includes(code) &&
                        (row.key !== 'account' || code === account),
                ),
                // On by default for electronic methods (ADR 0019); store credit and the account have none.
                needsReference:
                    !NEEDS_CUSTOMER.has(row.key ?? '') &&
                    row.needs_reference !== 0,
            },
        }))
        .filter(({ method }) => method.currencies.length > 0)
        .sort(
            (a, b) =>
                rank(a.row.key) - rank(b.row.key) ||
                (a.row.position ?? 0) - (b.row.position ?? 0),
        )
        .map(({ method }) => method);
}

/** The method price in force for a method and sale currency; null for none. */
export function methodPriceFor(
    rows: readonly MethodPriceRow[],
    methodId: string,
    saleCurrency: string,
    at: Date,
): MethodPriceRule | null {
    const row = inForce(
        rows.filter(
            (r) =>
                r.payment_method_id === methodId && r.currency === saleCurrency,
        ),
        at,
    );

    if (row === undefined || (isZero(row.percent) && row.fixed_minor === 0)) {
        return null;
    }

    return {
        type: row.type === 'discount' ? 'discount' : 'surcharge',
        percent: decimal(row.percent),
        ...(row.fixed_minor > 0
            ? { fixed: money(saleCurrency, row.fixed_minor) }
            : {}),
    };
}

/**
 * What the business pays on a tender (PAY-12): IMTT when the rule says the
 * business bears it, at the rate for the Harare day, then the provider's
 * fee. Cash carries none.
 */
export function feeRulesFor(
    rows: readonly FeeRuleRow[],
    imtt: readonly ImttRateRow[],
    method: Pick<TillMethod, 'id' | 'kind'>,
    tenderCurrency: string,
    at: Date,
    today: string,
): FeeRule[] {
    if (method.kind === 'cash') {
        return [];
    }

    const row = inForce(
        rows.filter(
            (r) =>
                r.payment_method_id === method.id &&
                r.currency === tenderCurrency,
        ),
        at,
    );

    if (row === undefined) {
        return [];
    }

    const rules: FeeRule[] = [];
    const imttRate =
        row.business_bears_imtt === 1
            ? imtt
                  .filter(
                      (r) =>
                          r.currency === tenderCurrency &&
                          r.effective_from <= today,
                  )
                  .sort((a, b) =>
                      b.effective_from.localeCompare(a.effective_from),
                  )[0]
            : undefined;

    if (imttRate !== undefined && !isZero(imttRate.rate_percent)) {
        rules.push({ percent: decimal(imttRate.rate_percent) });
    }

    if (!isZero(row.percent) || row.fixed_minor > 0) {
        rules.push({
            percent: decimal(row.percent),
            ...(row.fixed_minor > 0
                ? { fixed: money(tenderCurrency, row.fixed_minor) }
                : {}),
        });
    }

    return rules;
}

/**
 * The method price in force, small on its tile (CUR-09): "+2%",
 * "−USD 0.50" or "+1.5% + USD 0.10"; null when there is none.
 */
export function methodPriceText(rule: MethodPriceRule | null): string | null {
    if (rule === null) {
        return null;
    }

    const parts = [
        ...(isZero(rule.percent) ? [] : [`${decimal(rule.percent)}%`]),
        ...(rule.fixed === undefined || rule.fixed.minor === 0
            ? []
            : [format(rule.fixed)]),
    ];

    if (parts.length === 0) {
        return null;
    }

    return `${rule.type === 'discount' ? '−' : '+'}${parts.join(' + ')}`;
}

/** The longest reference a tender keeps (sale_tenders.reference). */
export const REFERENCE_LENGTH = 64;

/**
 * Whether a tender by this method needs a reference before the sale can
 * complete (PAY-10): electronic methods whose setting asks for one. Cash,
 * account and store credit never do.
 */
export function referenceRequired(
    method: Pick<TillMethod, 'kind' | 'needsReference'>,
): boolean {
    return method.kind === 'electronic' && method.needsReference;
}

/** What the reference is called for this method. */
export function referenceLabel(key: string | null): string {
    switch (key) {
        case 'ecocash':
            return t('pay.reference.ecocash');
        case 'onemoney':
            return t('pay.reference.onemoney');
        case 'card':
            return t('pay.reference.card');
        case 'bank_transfer':
            return t('pay.reference.bank_transfer');
        default:
            return t('pay.reference.other');
    }
}

/** What is stored: trimmed, at most 64 characters, null when blank. */
export function cleanReference(text: string | undefined): string | null {
    const trimmed = (text ?? '').trim().slice(0, REFERENCE_LENGTH).trim();

    return trimmed === '' ? null : trimmed;
}

/** The positions of the tenders still waiting for a reference they need. */
export function missingReferences(
    tenders: readonly {
        method: Pick<TillMethod, 'kind' | 'needsReference'>;
        reference?: string;
    }[],
): number[] {
    return tenders.flatMap((tender, i) =>
        referenceRequired(tender.method) &&
        cleanReference(tender.reference) === null
            ? [i]
            : [],
    );
}

/** The newest row whose start has passed; of two at the same time, the last saved. */
function inForce<T extends { effective_at: string; seq: number }>(
    rows: readonly T[],
    at: Date,
): T | undefined {
    const now = at.getTime();

    return rows
        .filter((row) => instant(row.effective_at) <= now)
        .sort(
            (a, b) =>
                instant(b.effective_at) - instant(a.effective_at) ||
                b.seq - a.seq,
        )[0];
}

function parseCodes(json: string | null): string[] {
    try {
        const codes: unknown = JSON.parse(json ?? '[]');

        return Array.isArray(codes)
            ? codes.filter((code): code is string => typeof code === 'string')
            : [];
    } catch {
        return [];
    }
}

/** "3.0000" -> "3": percentages as the kernel's vectors write them. */
function decimal(text: string): string {
    return text.includes('.') ? text.replace(/\.?0+$/, '') : text;
}

function isZero(text: string): boolean {
    return /^0*(\.0*)?$/.test(text);
}

const BUILT_IN: Readonly<Record<string, MessageKey>> = {
    cash: 'method.cash',
    card: 'method.card',
    bank_transfer: 'method.bank_transfer',
    ecocash: 'method.ecocash',
    onemoney: 'method.onemoney',
    account: 'method.account',
    store_credit: 'method.store_credit',
    // RET-04: an exchange credit (ADR 0026 part 9).
    exchange: 'method.exchange',
};

/** A built-in method's name in the till's language, or the business's own name. */
export function methodName(key: string | null, name: string | null): string {
    const builtIn = key === null ? undefined : BUILT_IN[key];

    return builtIn !== undefined ? t(builtIn) : (name ?? t('method.other'));
}
