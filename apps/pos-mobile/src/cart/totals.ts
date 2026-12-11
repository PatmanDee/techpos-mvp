import {
    calculateCart,
    methodDiscountLines,
    sum,
    type CartTotals,
    type CashDenominations,
    type Discount,
    type ExchangeRates,
    type Money,
    type RoundingDirection,
    type TaxCategory,
} from '@pos/core';
import type { CartLine } from './cart';

/**
 * The cart as @pos/core's calculateCart takes it (ADR 0002, ADR 0009, ADR
 * 0025): every total, discount share and VAT amount the till shows or
 * stores comes from the kernel the server checks against. Pure, so tested
 * on Node.
 */
export type SaleLineKind = 'item' | 'custom' | 'surcharge' | 'method_discount';

export type SaleLine = {
    /** The variant sold; null for a custom amount or a method price line. */
    itemId: string | null;
    kind: SaleLineKind;
    name: string;
    unitPrice: Money;
    /** Decimal string, up to 3 places. */
    quantity: string;
    taxCategory: TaxCategory;
    /** Set on method surcharge and discount lines, always tax-inclusive (ADR 0009). */
    priceIncludesTax?: boolean;
    discount?: Discount;
    note?: string;
    /** The till price before an override (POS-10). */
    listPrice?: Money;
    approvedBy?: string;
    /** The pack sold (a crate of 24), so stock moves by its factor (ADR 0026). */
    packId?: string;
};

/** What the till knows about selling in this business and shop. */
export type SaleTerms = {
    currency: string;
    pricesIncludeTax: boolean;
    rates: ExchangeRates;
    cash: CashDenominations;
    changeRounding: RoundingDirection;
};

/** A method surcharge or discount: no line discount, no share of the cart discount. */
export function isAdjustment(kind: SaleLineKind): boolean {
    return kind === 'surcharge' || kind === 'method_discount';
}

export function saleLinesOf(lines: readonly CartLine[]): SaleLine[] {
    return lines.map((line) => ({
        itemId: line.variantId,
        kind: line.kind,
        name: line.name,
        unitPrice: line.unitPrice,
        quantity: line.quantity,
        taxCategory: line.taxCategory,
        ...(line.discount === undefined ? {} : { discount: line.discount }),
        ...((line.note ?? '') === '' ? {} : { note: line.note }),
        ...(line.listPrice === undefined ? {} : { listPrice: line.listPrice }),
        ...(line.approvedBy === undefined
            ? {}
            : { approvedBy: line.approvedBy }),
        ...(line.packId === null ? {} : { packId: line.packId }),
    }));
}

export function cartTotals(
    lines: readonly Pick<
        SaleLine,
        | 'kind'
        | 'unitPrice'
        | 'quantity'
        | 'taxCategory'
        | 'priceIncludesTax'
        | 'discount'
    >[],
    terms: SaleTerms,
    cartDiscount?: Discount,
): CartTotals {
    return calculateCart({
        currency: terms.currency,
        pricesIncludeTax: terms.pricesIncludeTax,
        ...(cartDiscount === undefined ? {} : { cartDiscount }),
        lines: lines.map((line, i) => ({
            id: String(i),
            unitPrice: line.unitPrice,
            quantity: line.quantity,
            taxCategory: line.taxCategory,
            adjustment: isAdjustment(line.kind),
            ...(line.discount === undefined ? {} : { discount: line.discount }),
            ...(line.priceIncludesTax === undefined
                ? {}
                : { priceIncludesTax: line.priceIncludesTax }),
        })),
    });
}

/** One line before and after its own discount, from the kernel (the line sheet's preview). */
export function lineAmounts(
    line: CartLine,
    terms: SaleTerms,
): { gross: Money; discount: Money; amount: Money } {
    const [totals] = cartTotals(saleLinesOf([line]), terms).lines;

    if (totals === undefined) {
        throw new Error('A line has no totals.');
    }

    return {
        gross: totals.gross,
        discount: totals.lineDiscount,
        amount: totals.amount,
    };
}

/** POS-05: what a cart discount applies to, the items after their own discounts. */
export function cartDiscountBase(
    lines: readonly CartLine[],
    terms: SaleTerms,
): Money {
    return sum(
        terms.currency,
        cartTotals(saleLinesOf(lines), terms).lines.map((l) => l.amount),
    );
}

/**
 * CUR-09, ADR 0025: a method discount as one negative, tax-inclusive line
 * per VAT category of the cart, split by @pos/core's methodDiscountLines
 * in proportion to what the customer pays in each.
 */
export function methodDiscountSaleLines(
    adjustment: Money,
    cart: readonly CartLine[],
    totals: CartTotals,
    name: string,
): SaleLine[] {
    const categories = new Map(
        cart.map((line) => [line.taxCategory.code, line.taxCategory]),
    );
    const parts = methodDiscountLines(
        adjustment,
        cart.flatMap((line, i) => {
            const total = totals.lines[i]?.total;

            return total === undefined
                ? []
                : [{ code: line.taxCategory.code, total }];
        }),
    );

    return parts.flatMap(({ code, amount }) => {
        const taxCategory = categories.get(code);

        return taxCategory === undefined
            ? []
            : [
                  {
                      itemId: null,
                      kind: 'method_discount' as const,
                      name,
                      unitPrice: amount,
                      quantity: '1',
                      taxCategory,
                      priceIncludesTax: true,
                  },
              ];
    });
}
