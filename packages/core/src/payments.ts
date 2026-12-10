import {
    compare,
    exact,
    money,
    MoneyRuleViolation,
    negated,
    plus,
    sum,
    zero,
    type Money,
} from './money';
import { largestRemainder } from './allocation';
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

export type MethodPortion = {
    /** The part of the balance the tender pays, before its method price. */
    readonly portion: Money;
    /** The method price on that portion: positive surcharge, negative discount. */
    readonly adjustment: Money;
};

/**
 * What one tender pays towards the balance, with its method price (CUR-09).
 * The portion is the largest part of the balance, up to all of it, whose
 * price with the adjustment does not exceed what was paid. A tender that
 * pays more (cash) pays all of the balance; the rest is change. A tender
 * that cannot cover even the smallest portion pays none and carries no
 * adjustment.
 *
 * @param paid The tender in the sale currency.
 * @param remaining The balance before this tender, in the sale currency.
 */
export function methodPortion(
    paid: Money,
    remaining: Money,
    rule: MethodPriceRule,
): MethodPortion {
    if (paid.currency !== remaining.currency) {
        throw new MoneyRuleViolation(
            'A tender and the balance must be in the sale currency.',
        );
    }

    const priced = (portion: number): Money =>
        plus(
            money(paid.currency, portion),
            methodPriceAdjustment(money(paid.currency, portion), rule),
        );
    const fits = (portion: number): boolean =>
        compare(priced(portion), paid) <= 0;

    // The price of a portion never falls as the portion grows, so the
    // largest portion that fits is found by halving.
    let low = 0;
    let high = Math.max(0, remaining.minor);

    while (low < high) {
        const middle = low + Math.ceil((high - low) / 2);

        if (fits(middle)) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }

    const portion = money(paid.currency, low);

    return {
        portion,
        adjustment:
            low === 0
                ? zero(paid.currency)
                : methodPriceAdjustment(portion, rule),
    };
}

/**
 * A method discount as sale lines (CUR-09, ADR 0025): one negative,
 * tax-inclusive line per VAT category the sale has, sharing the discount in
 * proportion to what the customer pays in each (largest remainder, ties to
 * the first category sold). A discount lowers the price of what was sold,
 * so it carries the goods' VAT; a zero-rated basket never earns negative
 * standard-rate VAT. A category whose share is nothing gets no line.
 * Mirrors MethodPrice::discountLines.
 *
 * @param discount The method's adjustment: zero or negative.
 * @param lines The item lines' totals with their VAT category, in sale order.
 */
export function methodDiscountLines(
    discount: Money,
    lines: readonly { readonly code: string; readonly total: Money }[],
): { code: string; amount: Money }[] {
    if (discount.minor > 0) {
        throw new RangeError('A method discount cannot be positive.');
    }

    if (discount.minor === 0 || lines.length === 0) {
        return [];
    }

    const totals = new Map<string, Money>();

    for (const line of lines) {
        if (line.total.currency !== discount.currency) {
            throw new MoneyRuleViolation(
                'A method discount and the lines must be in one currency.',
            );
        }

        totals.set(
            line.code,
            plus(totals.get(line.code) ?? zero(discount.currency), line.total),
        );
    }

    const codes = [...totals.keys()];
    const shares = largestRemainder(
        discount,
        codes.map((code) => totals.get(code)?.minor ?? 0),
    );

    return codes.flatMap((code, i) => {
        const amount = shares[i];

        return amount === undefined || amount.minor === 0
            ? []
            : [{ code, amount }];
    });
}
