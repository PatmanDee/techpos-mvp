import {
    compare,
    exchangeSplit,
    MoneyRuleViolation,
    sum,
    type ExchangeSplit,
    type Money,
} from '@pos/core';
import type { PayTender } from '../pay/settle';
import type { PayBackStep } from '../refund/refund';
import type { TillMethod } from '../till/payments';

/**
 * RET-04 (ADR 0026 part 9, ADR 0025 slice 11): an exchange on the till is a
 * refund of the returned goods and a new sale in one flow. The returned
 * goods are worth what the refund kernel gives back at the original sale's
 * stored terms; that credit pays for the new goods first. The customer pays
 * the rest of the new sale as usual, or is paid the rest of the refund back
 * at the stored rates. Pure, so it is tested on Node.
 */

/** Why the receipt cannot start an exchange; 'off' hides the button. */
export type ExchangeBlock = 'off' | 'voided' | 'currency' | 'nothing_left';

export function exchangeBlock(
    sale: { currency: string },
    at: {
        /** The TillExchange flag (features.till_exchange). */
        on: boolean;
        /** The till sells in one currency; the credit is never converted. */
        tillCurrency: string;
        voided: boolean;
        nothingLeft: boolean;
    },
): ExchangeBlock | null {
    if (!at.on) {
        return 'off';
    }

    if (at.voided) {
        return 'voided';
    }

    if (sale.currency !== at.tillCurrency) {
        return 'currency';
    }

    return at.nothingLeft ? 'nothing_left' : null;
}

/** The split of an exchange, or null when the cart is in another currency. */
export function planExchange(
    returned: Money,
    newTotal: Money,
): ExchangeSplit | null {
    try {
        return exchangeSplit(returned, newTotal);
    } catch (e) {
        if (e instanceof MoneyRuleViolation) {
            return null;
        }

        throw e;
    }
}

/** The credit as a payment method on the Pay screen: never typed, never removed. */
export const EXCHANGE_METHOD: TillMethod = {
    id: 'exchange',
    key: 'exchange',
    name: null,
    kind: 'exchange',
    currencies: [],
    needsReference: false,
};

export function creditTender(credit: Money): PayTender {
    return { method: EXCHANGE_METHOD, amount: credit, rule: null, fees: [] };
}

/** The new sale's tenders: the credit first (when there is one), then the cashier's. */
export function withCredit(
    credit: Money,
    tenders: readonly PayTender[],
): PayTender[] {
    return credit.minor > 0 ? [creditTender(credit), ...tenders] : [...tenders];
}

/** The refund's payouts: the credit put on the new sale first, then the rest paid back. */
export function exchangeSteps(
    credit: Money,
    given: readonly PayBackStep[],
): PayBackStep[] {
    return credit.minor > 0
        ? [{ kind: 'exchange', method: null, amount: credit }, ...given]
        : [...given];
}

/**
 * The two halves agree: what the refund puts on the new sale is what the
 * new sale takes as credit, in one currency. The server checks the same
 * (exchange_mismatch).
 */
export function creditsMatch(
    payouts: readonly { kind: string; amount: Money }[],
    tenders: readonly { kind: string; amount: Money }[],
): boolean {
    const given = payouts.filter((p) => p.kind === 'exchange');
    const taken = tenders.filter((t) => t.kind === 'exchange');

    if (given.length === 0 || taken.length === 0) {
        return given.length === taken.length;
    }

    const currency = given[0]?.amount.currency ?? '';

    if ([...given, ...taken].some((row) => row.amount.currency !== currency)) {
        return false;
    }

    return (
        compare(
            sum(
                currency,
                given.map((p) => p.amount),
            ),
            sum(
                currency,
                taken.map((t) => t.amount),
            ),
        ) === 0
    );
}
