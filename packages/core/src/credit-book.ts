import {
    compare,
    minus,
    money,
    plus,
    sameCurrency,
    sum,
    zero,
    type Money,
} from './money';
import { returnFirst } from './return-first';

/**
 * The credit book (CRD-01 to CRD-03, CRD-06, ADR 0033). Mirrors
 * App\Domain\Money\CreditBook; both pass test-vectors/credit-book.json.
 *
 * A customer's account has one currency. An entry in it is above zero when
 * it adds to what they owe (a sale on account, an opening balance) and
 * below zero when it takes away (a payment, a refund, a void). Amounts in
 * other currencies are converted once, when the entry is written, at the
 * stored rate (ADR 0002), never here.
 */

/** CRD-01: what the customer owes; below zero when they are in credit. */
export function creditBalance(
    currency: string,
    entries: readonly Money[],
): Money {
    return sum(currency, entries);
}

/**
 * CRD-02: how much more a till may put on the account without a manager:
 * the limit, less the balance it last synced and its own entries still
 * waiting to upload. Never below zero.
 */
export function creditAvailable(
    limit: Money,
    synced: Money,
    pending: readonly Money[],
): Money {
    const left = minus(limit, plus(synced, sum(synced.currency, pending)));

    return left.minor < 0 ? zero(limit.currency) : left;
}

/** CRD-02, ADR 0006: a balance over the limit is flagged, never refused. */
export function creditExceeds(balance: Money, limit: Money): boolean {
    return compare(balance, limit) > 0;
}

export type AgingEntry = {
    amount: Money;
    /** Whole Harare days from the entry to the report's day. */
    ageDays: number;
    /** Past its due date (the terms) on the report's day. */
    overdue: boolean;
};

export type Aging = {
    days0To30: Money;
    days31To60: Money;
    days61To90: Money;
    days90Plus: Money;
    overdue: Money;
    /** Paid beyond every charge: the customer is in credit. */
    unapplied: Money;
};

/**
 * CRD-06: what is still owed by age. Payments and other credits clear the
 * oldest charges first, whatever their own dates; what is left of each
 * charge falls in 0–30, 31–60, 61–90 or 90+ days.
 */
export function creditAging(
    currency: string,
    entries: readonly AgingEntry[],
): Aging {
    for (const entry of entries) {
        sameCurrency(entry.amount, zero(currency));
    }

    let credit = -sum(
        currency,
        entries.filter((e) => e.amount.minor < 0).map((e) => e.amount),
    ).minor;
    const charges = entries
        .map((entry, at) => ({ entry, at }))
        .filter(({ entry }) => entry.amount.minor > 0)
        .sort((a, b) => b.entry.ageDays - a.entry.ageDays || a.at - b.at);
    const buckets = [0, 0, 0, 0];
    let overdue = 0;

    for (const { entry } of charges) {
        const cleared = Math.min(credit, entry.amount.minor);
        const open = entry.amount.minor - cleared;
        credit -= cleared;

        const age = entry.ageDays;
        const bucket = age > 90 ? 3 : age > 60 ? 2 : age > 30 ? 1 : 0;
        buckets[bucket] = (buckets[bucket] ?? 0) + open;
        overdue += entry.overdue ? open : 0;
    }

    const m = (minor: number): Money => money(currency, minor);

    return {
        days0To30: m(buckets[0] ?? 0),
        days31To60: m(buckets[1] ?? 0),
        days61To90: m(buckets[2] ?? 0),
        days90Plus: m(buckets[3] ?? 0),
        overdue: m(overdue),
        unapplied: m(credit),
    };
}

/**
 * CRD-03, ADR 0033: how much of a refund goes back to the account first:
 * what the account paid for the sale, less what earlier refunds put back,
 * never more than is owed now. In the sale currency.
 */
export function refundToAccount(
    owed: Money,
    accountPaid: Money,
    accountRefunded: Money,
): Money {
    return returnFirst(owed, accountPaid, accountRefunded);
}
