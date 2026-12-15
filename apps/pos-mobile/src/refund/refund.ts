import {
    ExchangeRates,
    instant,
    minus,
    money,
    Payout,
    plus,
    refundLines,
    refundToAccount,
    refundToWallet,
    sum,
    toIncrement,
    zero,
    type CashDenominations,
    type Money,
    type PayoutKind,
    type PayoutPart,
    type RefundTotals,
    type RoundingDirection,
} from '@pos/core';
import { voidBlockByShift } from '../shifts/shift';
import { textOf, thousandths } from '../quantity';

/**
 * RET-02, RET-03, RET-06 (ADR 0026): what the till works out before it
 * writes a refund or a void, from the rows this phone holds. The money is
 * @pos/core's (refundLines, Payout), which pass the same test vectors as
 * the server. Pure, so it is tested on Node.
 */

/** A stored sale line, as the refund screen reads it. */
export type RefundSaleLine = {
    id: string;
    /** item, custom, surcharge or method_discount. */
    kind: string | null;
    name: string;
    item_id: string | null;
    quantity: string;
    total_minor: number;
    tax_minor: number;
};

/** A line of a refund already stored against the sale, from any phone. */
export type PriorRefundLine = { sale_line_id: string; quantity: string };

export type Refundable = {
    id: string;
    name: string;
    sold: string;
    refunded: string;
    /** Sold minus refunded, never below zero. */
    left: string;
};

const ADJUSTMENTS = new Set(['surcharge', 'method_discount']);

function isAdjustment(line: RefundSaleLine): boolean {
    return ADJUSTMENTS.has(line.kind ?? '');
}

function refundedBefore(
    prior: readonly PriorRefundLine[],
): Map<string, bigint> {
    const done = new Map<string, bigint>();

    for (const line of prior) {
        done.set(
            line.sale_line_id,
            (done.get(line.sale_line_id) ?? 0n) + thousandths(line.quantity),
        );
    }

    return done;
}

/** RET-02: the goods of the sale, with how much of each may still come back. */
export function refundable(
    lines: readonly RefundSaleLine[],
    prior: readonly PriorRefundLine[],
): Refundable[] {
    const done = refundedBefore(prior);

    return lines
        .filter((line) => !isAdjustment(line))
        .map((line) => {
            const sold = thousandths(line.quantity);
            const refunded = done.get(line.id) ?? 0n;
            const left = sold > refunded ? sold - refunded : 0n;

            return {
                id: line.id,
                name: line.name,
                sold: textOf(sold),
                refunded: textOf(refunded),
                left: textOf(left),
            };
        });
}

/** The − / + steppers: one unit at a time, kept between nothing and what is left. */
export function nudge(picked: string, left: string, by: 1 | -1): string {
    const next = thousandths(picked) + BigInt(by) * 1000n;
    const most = thousandths(left);

    return textOf(next < 0n ? 0n : next > most ? most : next);
}

/**
 * What the picked quantities give back, adjustments included. Lines picked
 * at zero are left out. Throws RefundRefused when nothing is picked or more
 * than is left.
 */
export function planRefund(
    currency: string,
    lines: readonly RefundSaleLine[],
    prior: readonly PriorRefundLine[],
    picks: Readonly<Record<string, string>>,
): RefundTotals {
    const refunded: Record<string, string> = {};

    for (const [id, quantity] of refundedBefore(prior)) {
        refunded[id] = textOf(quantity);
    }

    const refund: Record<string, string> = {};

    for (const [id, quantity] of Object.entries(picks)) {
        if (thousandths(quantity) > 0n) {
            refund[id] = quantity;
        }
    }

    return refundLines(
        currency,
        lines.map((line) => ({
            id: line.id,
            adjustment: isAdjustment(line),
            quantity: line.quantity,
            total: money(currency, line.total_minor),
            tax: money(currency, line.tax_minor),
        })),
        refunded,
        refund,
    );
}

/**
 * RET-03: the rates the sale stored (its own and every tender's and change
 * part's), and today's only for a currency the sale did not use. Throws
 * when the stored rates cannot be read or the base currency has changed.
 */
export function refundRates(
    sale: { currency: string; base_currency: string; rate: string },
    parts: readonly { currency: string; rate: string }[],
    today: ExchangeRates,
): ExchangeRates {
    const stored: Record<string, string> = { [sale.currency]: sale.rate };

    for (const part of parts) {
        stored[part.currency] ??= part.rate;
    }

    return ExchangeRates.of(sale.base_currency, stored).withFallback(today);
}

/** A payout the cashier chose; replayed on every change, like the Pay screen. */
export type PayBackStep = {
    kind: PayoutKind;
    /** "cash", a method key, "wallet", or a custom method's id. */
    method: string | null;
    amount: Money;
};

export type PayBackState = {
    parts: PayoutPart[];
    outstanding: Money;
    /** The rounding line once nothing more is owed; null while it is. */
    rounding: Money | null;
    /** Why the first refused step was refused; later steps are dropped. */
    problem: string | null;
    /** What is owed in a currency, rounded to its smallest cash (Payout.suggest). */
    suggest: (currency: string) => Money;
    /**
     * The amount to offer for a payout: cash as suggest; electronic and
     * wallet rounded down to the minor unit, as they may not exceed what
     * is owed.
     */
    suggestFor: (kind: PayoutKind, currency: string) => Money;
};

/** RET-02, RET-03: paying the refund back with the Payout kernel. */
export function payBack(
    owed: Money,
    rates: ExchangeRates,
    cash: CashDenominations,
    direction: RoundingDirection,
    steps: readonly PayBackStep[],
): PayBackState {
    const payout = new Payout(owed, rates, cash, direction);
    let problem: string | null = null;

    for (const step of steps) {
        try {
            payout.give(step.kind, step.amount, step.method);
        } catch (error) {
            problem = error instanceof Error ? error.message : String(error);
            break;
        }
    }

    let rounding: Money | null = null;

    try {
        rounding = payout.complete();
    } catch {
        rounding = null;
    }

    return {
        parts: [...payout.parts],
        outstanding: payout.outstanding(),
        rounding,
        problem,
        suggest: (currency) => payout.suggest(currency),
        suggestFor: (kind, currency) => {
            if (kind === 'cash') {
                return payout.suggest(currency);
            }

            const left = payout.outstanding();

            return left.minor <= 0
                ? zero(currency)
                : toIncrement(
                      rates.exactIn(left, currency),
                      money(currency, 1),
                      'down',
                  );
        },
    };
}

/** A sale tender or an earlier refund payout, in the sale's currency. */
export type WalletPart = { kind: string; in_sale_currency_minor: number };

/**
 * WAL-03 (ADR 0032): how much of this refund goes back to the customer's
 * wallet first: what the wallet paid for the sale, less what earlier
 * refunds already put back, and never more than is owed (@pos/core
 * refundToWallet, the server's Money\Wallet::refundToWallet).
 */
export function walletBack(
    owed: Money,
    tenders: readonly WalletPart[],
    priorPayouts: readonly WalletPart[],
): Money {
    const walletSum = (parts: readonly WalletPart[]): Money =>
        sum(
            owed.currency,
            parts
                .filter((p) => p.kind === 'wallet')
                .map((p) => money(owed.currency, p.in_sale_currency_minor)),
        );

    return refundToWallet(owed, walletSum(tenders), walletSum(priorPayouts));
}

/**
 * CRD-03 (ADR 0033): how much of this refund goes back to the customer's
 * account first: what the account paid for the sale, less what earlier
 * refunds already put back, and never more than is owed (@pos/core
 * refundToAccount, the server's Money\CreditBook::refundToAccount).
 */
export function accountBack(
    owed: Money,
    tenders: readonly WalletPart[],
    priorPayouts: readonly WalletPart[],
): Money {
    const accountSum = (parts: readonly WalletPart[]): Money =>
        sum(
            owed.currency,
            parts
                .filter((p) => p.kind === 'account')
                .map((p) => money(owed.currency, p.in_sale_currency_minor)),
        );

    return refundToAccount(owed, accountSum(tenders), accountSum(priorPayouts));
}

/** Harare is UTC+2 all year (no daylight saving). */
const HARARE_OFFSET_MS = 2 * 60 * 60 * 1000;

/** The calendar day a time falls on in Harare, e.g. "2026-12-10". */
export function hararDay(time: string | Date): string {
    const ms = typeof time === 'string' ? instant(time) : time.getTime();

    return new Date(ms + HARARE_OFFSET_MS).toISOString().slice(0, 10);
}

export type VoidBlock =
    | 'voided'
    | 'refunded'
    | 'exchange'
    | 'other_device'
    | 'other_day'
    | 'other_shift';

/**
 * RET-06, ADR 0026: a sale may be voided on the till that made it, once,
 * only before any refund, and never when an exchange credit paid for it;
 * in the shift it was sold in while that shift is open (ADR 0034), or for
 * a sale from before shifts, on the same Harare day. Null when it may.
 * Mirrors App\Domain\Sales\CheckVoid.
 */
export function voidBlock(
    sale: { device_id: string; device_created_at: string },
    at: {
        deviceId: string;
        now: Date;
        voided: boolean;
        refunded: boolean;
        /** RET-04: paid with an exchange credit; refunded instead (ADR 0026 part 9). */
        exchanged?: boolean;
        /** ADR 0034: the shift the sale was made in; null before shifts. */
        saleShiftId?: string | null;
        /** ADR 0034: this till's open shift; null with none. */
        openShiftId?: string | null;
    },
): VoidBlock | null {
    if (at.voided) {
        return 'voided';
    }

    if (at.refunded) {
        return 'refunded';
    }

    if (at.exchanged === true) {
        return 'exchange';
    }

    if (sale.device_id !== at.deviceId) {
        return 'other_device';
    }

    const byShift = voidBlockByShift(
        at.saleShiftId ?? null,
        at.openShiftId ?? null,
    );

    if (byShift !== undefined) {
        return byShift;
    }

    return hararDay(sale.device_created_at) === hararDay(at.now)
        ? null
        : 'other_day';
}

/** What a void hands back: the net cash per currency and each electronic payment. */
export function voidPayback(
    tenders: readonly {
        kind: string;
        method: string;
        method_name: string | null;
        currency: string;
        amount_minor: number;
    }[],
    change: readonly { kind: string; currency: string; amount_minor: number }[],
): {
    cash: Money[];
    electronic: { method: string; method_name: string | null; amount: Money }[];
} {
    const cash = new Map<string, Money>();
    const electronic: {
        method: string;
        method_name: string | null;
        amount: Money;
    }[] = [];

    for (const tender of tenders) {
        const amount = money(tender.currency, tender.amount_minor);

        if (tender.kind === 'cash') {
            cash.set(
                tender.currency,
                plus(
                    cash.get(tender.currency) ?? zero(tender.currency),
                    amount,
                ),
            );
        } else {
            electronic.push({
                method: tender.method,
                method_name: tender.method_name,
                amount,
            });
        }
    }

    for (const part of change) {
        if (part.kind === 'cash') {
            cash.set(
                part.currency,
                minus(
                    cash.get(part.currency) ?? zero(part.currency),
                    money(part.currency, part.amount_minor),
                ),
            );
        }
    }

    return {
        cash: [...cash.values()].filter((amount) => amount.minor !== 0),
        electronic,
    };
}
