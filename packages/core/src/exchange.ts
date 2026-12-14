import { compare, minus, MoneyRuleViolation, type Money } from './money';

/**
 * An exchange (RET-04, ADR 0026 part 9): goods come back as a refund and new
 * goods go out as a sale, in one flow. Mirrors App\Domain\Money\Exchange;
 * both pass test-vectors/exchanges.json.
 */
export type ExchangeSplit = {
    /** What the returned goods put on the new sale. */
    credit: Money;
    /** What the customer still pays for the new goods. */
    toPay: Money;
    /** What is paid back to the customer, at the original sale's stored rates. */
    toPayBack: Money;
};

/**
 * credit = the smaller of the two; the customer pays the rest of the new
 * sale, and is paid back the rest of the refund. One currency only.
 */
export function exchangeSplit(returned: Money, newTotal: Money): ExchangeSplit {
    if (returned.currency !== newTotal.currency) {
        throw new MoneyRuleViolation(
            'An exchange credit must be in the sale currency.',
        );
    }

    if (returned.minor < 0 || newTotal.minor < 0) {
        throw new MoneyRuleViolation(
            'An exchange cannot be worth less than nothing.',
        );
    }

    const credit = compare(returned, newTotal) < 0 ? returned : newTotal;

    return {
        credit,
        toPay: minus(newTotal, credit),
        toPayBack: minus(returned, credit),
    };
}
