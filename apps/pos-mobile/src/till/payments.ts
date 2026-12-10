import {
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
};

/** Account and store credit name a customer, which comes with Stage 6. */
const NEEDS_CUSTOMER = new Set(['account', 'store_credit']);

export function tillMethods(
    rows: readonly PaymentMethodRow[],
    accepted: readonly string[],
): TillMethod[] {
    return rows
        .filter(
            (row) => row.enabled === 1 && !NEEDS_CUSTOMER.has(row.key ?? ''),
        )
        .map((row) => ({
            row,
            method: {
                id: row.id,
                key: row.key,
                name: row.name,
                kind: (row.key === 'cash'
                    ? 'cash'
                    : 'electronic') as TenderKind,
                currencies: parseCodes(row.currencies).filter((code) =>
                    accepted.includes(code),
                ),
            },
        }))
        .filter(({ method }) => method.currencies.length > 0)
        .sort(
            (a, b) =>
                Number(b.method.kind === 'cash') -
                    Number(a.method.kind === 'cash') ||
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

export type MethodIcon = 'cash' | 'card' | 'phone' | 'bank';

/** The icon on a sale row and a method chip. */
export function methodIcon(key: string | null): MethodIcon {
    switch (key) {
        case 'cash':
            return 'cash';
        case 'ecocash':
        case 'onemoney':
            return 'phone';
        case 'bank_transfer':
            return 'bank';
        default:
            return 'card';
    }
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
};

/** A built-in method's name in the till's language, or the business's own name. */
export function methodName(key: string | null, name: string | null): string {
    const builtIn = key === null ? undefined : BUILT_IN[key];

    return builtIn !== undefined ? t(builtIn) : (name ?? t('method.other'));
}
