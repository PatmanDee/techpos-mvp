import {
    compare,
    exact,
    MoneyRuleViolation,
    negated,
    plus,
    sum,
    zero,
    type Money,
} from './money';
import { toMinor } from './rounding';
import { paymentFee, type FeeRule } from './settlement';

/**
 * Price per payment method (CUR-09) and the fees on one tender (PAY-12),
 * ADR 0002, ADR 0009, ADR 0019. Mirrors
 * App\Domain\Money\Payments\{MethodPrice, PaymentFee}.
 */

/** A surcharge or discount: a percentage of the portion paid, plus a fixed amount in the sale currency. */
export type MethodPriceRule = {
    readonly type: 'surcharge' | 'discount';
    readonly percent: string;
    readonly fixed?: Money;
};

export type FeeBreakdown = {
    /** One part per rule, in the order given (IMTT first, then the provider's fee). */
    readonly parts: readonly Money[];
    readonly total: Money;
};

/**
 * The adjustment for the portion of the sale paid by one method: positive
 * for a surcharge, negative for a discount (never more than the portion).
 */
export function methodPriceAdjustment(
    portion: Money,
    rule: MethodPriceRule,
): Money {
    const fixed = rule.fixed ?? zero(portion.currency);

    if (fixed.currency !== portion.currency) {
        throw new MoneyRuleViolation(
            'A fixed method price must be in the sale currency.',
        );
    }

    const amount = plus(
        toMinor(
            exact(portion).times(rule.percent).dividedBy(100),
            portion.currency,
        ),
        fixed,
    );

    if (rule.type === 'surcharge') {
        return amount;
    }

    return negated(compare(amount, portion) > 0 ? portion : amount);
}

/** Several fees on one tender, each worked out and rounded on its own, then added. */
export function paymentFees(
    tender: Money,
    rules: readonly FeeRule[],
): FeeBreakdown {
    const parts = rules.map((rule) => paymentFee(tender, rule));

    return { parts, total: sum(tender.currency, parts) };
}
