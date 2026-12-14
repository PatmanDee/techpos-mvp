import {
    exact,
    fractionDigits,
    money,
    MoneyRuleViolation,
    plus,
    type Money,
} from './money';
import { Ratio } from './ratio';
import { toMinor } from './rounding';

/** One sale (or a refund, below zero) and the rate stored with it. */
export type SpendAmount = {
    amount: Money;
    /** Units of the amount's currency per 1 base unit, as stored on the sale. */
    rate: string;
};

export type CustomerSpend = {
    /** Every amount at its own rate, summed exactly and rounded once, half up. */
    inBase: Money;
    /** The net in each currency, by currency code. */
    perCurrency: Money[];
};

/**
 * What a customer spent (CUS-03, ADR 0031): their sales less refunds, in
 * the base currency and per currency. Stored rates are never recomputed.
 * Mirrors App\Domain\Money\CustomerSpend; both pass
 * test-vectors/customer-spend.json.
 */
export function customerSpend(
    amounts: readonly SpendAmount[],
    base: string,
): CustomerSpend {
    fractionDigits(base);
    let total = Ratio.zero();
    const nets = new Map<string, Money>();

    for (const { amount, rate } of amounts) {
        const value = storedRate(rate);

        if (amount.currency === base && value.compare(1) !== 0) {
            throw new MoneyRuleViolation(
                'The base currency is always at rate 1.',
            );
        }

        total = total.plus(exact(amount).dividedBy(value));
        const net = nets.get(amount.currency);
        nets.set(
            amount.currency,
            net === undefined ? amount : plus(net, amount),
        );
    }

    const codes = [...nets.keys()].sort();

    return {
        inBase: toMinor(total, base),
        perCurrency: codes.map((code) => nets.get(code) ?? money(code, 0)),
    };
}

function storedRate(rate: string): Ratio {
    if (!/^\d+(\.\d+)?$/.test(rate)) {
        throw new MoneyRuleViolation('A stored rate must be a decimal number.');
    }

    const value = Ratio.of(rate);

    if (!value.isPositive()) {
        throw new MoneyRuleViolation('A stored rate must be above zero.');
    }

    return value;
}
