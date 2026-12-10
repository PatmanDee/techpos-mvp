import { largestRemainder } from './allocation';
import {
    compare,
    exact,
    minus,
    money,
    MoneyRuleViolation,
    plus,
    zero,
    type Money,
} from './money';
import { Ratio } from './ratio';
import { toMinor } from './rounding';
import { taxAddedTo, taxIncludedIn } from './tax';

/**
 * Cart totals (POS-04, POS-05, TAX-01 to TAX-04, ADR 0002, ADR 0009).
 * Mirrors App\Domain\Money\Cart\CartCalculator:
 *
 * 1. Line gross = unit price x quantity, rounded half up.
 * 2. Line discount, then the cart discount allocated across the item lines
 *    in proportion to their discounted amounts (largest remainder).
 *    Adjustment lines (method surcharges and discounts) take no share.
 * 3. Tax per (category, inclusive or not) on the group total, allocated back
 *    to the group's lines.
 */

export type Discount = { readonly percent: string } | { readonly fixed: Money };

export type TaxCategory = { readonly code: string; readonly rate: string };

export type CartLine = {
    readonly id: string;
    readonly unitPrice: Money;
    /** Decimal string, up to 3 places. */
    readonly quantity: string;
    readonly taxCategory: TaxCategory;
    readonly discount?: Discount;
    /** Overrides the business setting for this line (e.g. a method surcharge). */
    readonly priceIncludesTax?: boolean;
    /**
     * A method surcharge or method discount line (ADR 0009, ADR 0025): it may
     * be negative, takes no line discount and no share of the cart discount.
     */
    readonly adjustment?: boolean;
};

export type LineTotals = {
    readonly id: string;
    readonly gross: Money;
    readonly lineDiscount: Money;
    readonly cartDiscount: Money;
    readonly amount: Money;
    readonly tax: Money;
    readonly total: Money;
};

export type CartTotals = {
    readonly lines: LineTotals[];
    readonly subtotal: Money;
    readonly discountTotal: Money;
    readonly taxTotal: Money;
    readonly total: Money;
    readonly taxByCategory: Record<string, Money>;
};

export type CartInput = {
    readonly currency: string;
    readonly lines: readonly CartLine[];
    readonly pricesIncludeTax: boolean;
    readonly taxEnabled?: boolean;
    readonly cartDiscount?: Discount;
};

const QUANTITY = /^\d+(\.\d{1,3})?$/;

/** A percentage rounds half up; a fixed amount is capped at the base. */
export function discountOf(discount: Discount, base: Money): Money {
    if ('percent' in discount) {
        const percent = Ratio.of(discount.percent);

        if (percent.isNegative() || percent.compare(100) > 0) {
            throw new RangeError(
                'A discount percentage must be between 0 and 100.',
            );
        }

        return toMinor(
            exact(base).times(percent).dividedBy(100),
            base.currency,
        );
    }

    if (discount.fixed.minor < 0) {
        throw new RangeError('A discount amount cannot be negative.');
    }

    if (discount.fixed.currency !== base.currency) {
        throw new MoneyRuleViolation(
            'A fixed discount must be in the sale currency.',
        );
    }

    return compare(discount.fixed, base) > 0 ? base : discount.fixed;
}

/**
 * Whether a discount is within a role's maximum (POS-05, EMP-05): discount
 * x 100 <= base x max percent, compared exactly. Above it, the till asks
 * for a manager PIN. Mirrors Discount::withinLimit.
 */
export function discountWithinLimit(
    discount: Money,
    base: Money,
    maxPercent: string,
): boolean {
    if (discount.currency !== base.currency) {
        throw new MoneyRuleViolation(
            'A discount and its base must be in one currency.',
        );
    }

    return (
        exact(discount)
            .times(100)
            .compare(exact(base).times(Ratio.of(maxPercent))) <= 0
    );
}

export function calculateCart(input: CartInput): CartTotals {
    const { currency, lines, pricesIncludeTax } = input;
    const taxEnabled = input.taxEnabled ?? true;
    const none = zero(currency);

    const gross = lines.map((line) => {
        if (line.unitPrice.currency !== currency) {
            throw new MoneyRuleViolation(
                `Line [${line.id}] is not priced in the sale currency.`,
            );
        }

        if (line.unitPrice.minor < 0 && line.adjustment !== true) {
            throw new RangeError(
                `Line [${line.id}]: unit price cannot be negative.`,
            );
        }

        if (line.adjustment === true && line.discount !== undefined) {
            throw new RangeError(
                `Line [${line.id}]: an adjustment line takes no discount.`,
            );
        }

        if (
            !QUANTITY.test(line.quantity) ||
            !Ratio.of(line.quantity).isPositive()
        ) {
            throw new RangeError(
                `Line [${line.id}]: quantity must be positive with at most 3 decimal places.`,
            );
        }

        return toMinor(exact(line.unitPrice).times(line.quantity), currency);
    });

    const lineDiscount = lines.map((line, i) =>
        line.discount ? discountOf(line.discount, at(gross, i)) : none,
    );
    const afterLineDiscount = gross.map((g, i) =>
        minus(g, at(lineDiscount, i)),
    );

    const cartShares = afterLineDiscount.map(() => none);
    const items = lines.flatMap((line, i) =>
        line.adjustment === true ? [] : [i],
    );

    if (input.cartDiscount !== undefined && items.length > 0) {
        const base = items.reduce(
            (acc, i) => plus(acc, at(afterLineDiscount, i)),
            none,
        );
        const shares = largestRemainder(
            discountOf(input.cartDiscount, base),
            items.map((i) => at(afterLineDiscount, i).minor),
        );

        items.forEach((i, n) => {
            cartShares[i] = at(shares, n);
        });
    }

    const amount = afterLineDiscount.map((m, i) => minus(m, at(cartShares, i)));
    const tax = amount.map(() => none);
    const taxByCategory: Record<string, Money> = {};

    if (taxEnabled) {
        const groups = new Map<string, number[]>();

        lines.forEach((line, i) => {
            const inclusive = line.priceIncludesTax ?? pricesIncludeTax;
            const key = `${line.taxCategory.code}|${inclusive ? 'inc' : 'exc'}`;
            groups.set(key, [...(groups.get(key) ?? []), i]);
        });

        for (const [key, indexes] of groups) {
            const category = at(lines, at(indexes, 0)).taxCategory;
            const groupTotal = indexes.reduce(
                (acc, i) => plus(acc, at(amount, i)),
                none,
            );
            const groupTax = key.endsWith('|inc')
                ? taxIncludedIn(groupTotal, category.rate)
                : taxAddedTo(groupTotal, category.rate);
            const shares = largestRemainder(
                groupTax,
                indexes.map((i) => at(amount, i).minor),
            );

            indexes.forEach((i, n) => {
                tax[i] = at(shares, n);
            });

            taxByCategory[category.code] = plus(
                taxByCategory[category.code] ?? none,
                groupTax,
            );
        }
    }

    const results: LineTotals[] = lines.map((line, i) => {
        const inclusive = line.priceIncludesTax ?? pricesIncludeTax;
        const lineAmount = at(amount, i);
        const lineTax = at(tax, i);

        return {
            id: line.id,
            gross: at(gross, i),
            lineDiscount: at(lineDiscount, i),
            cartDiscount: at(cartShares, i),
            amount: lineAmount,
            tax: lineTax,
            total:
                inclusive || !taxEnabled
                    ? lineAmount
                    : plus(lineAmount, lineTax),
        };
    });

    const add = (pick: (l: LineTotals) => Money): Money =>
        results.reduce((acc, l) => plus(acc, pick(l)), none);

    return {
        lines: results,
        subtotal: add((l) => l.gross),
        discountTotal: money(
            currency,
            add((l) => l.lineDiscount).minor + add((l) => l.cartDiscount).minor,
        ),
        taxTotal: add((l) => l.tax),
        total: add((l) => l.total),
        taxByCategory,
    };
}

function at<T>(items: readonly T[], index: number): T {
    const item = items[index];

    if (item === undefined) {
        throw new RangeError(`No item at ${index}.`);
    }

    return item;
}
