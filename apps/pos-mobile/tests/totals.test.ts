import { ExchangeRates, money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import type { CartLine } from '../src/cart/cart';
import {
    cartTotals,
    lineAmounts,
    methodDiscountSaleLines,
    saleLinesOf,
    type SaleTerms,
} from '../src/cart/totals';

/*
| ADR 0025 slice 3: the cart's lines and discounts as @pos/core's cart
| takes them, and a method discount as negative tax-inclusive lines.
*/

const terms: SaleTerms = {
    currency: 'USD',
    pricesIncludeTax: true,
    rates: ExchangeRates.of('USD', { ZWG: '26.5' }),
    cash: { USD: 100 },
    changeRounding: 'up',
};
const standard = { code: 'standard', rate: '15.5' };
const zero = { code: 'zero', rate: '0' };

const line = (overrides: Partial<CartLine>): CartLine => ({
    key: 'v:',
    variantId: 'v',
    packId: null,
    name: 'Bread',
    unit: 'each',
    unitPrice: money('USD', 1000),
    quantity: '1',
    taxCategory: standard,
    kind: 'item',
    ...overrides,
});

describe('saleLinesOf', () => {
    it('carries the kind, discount, note, override and approver of each line', () => {
        const [sold] = saleLinesOf([
            line({
                discount: { percent: '10' },
                note: 'Gift',
                listPrice: money('USD', 1200),
                approvedBy: 'm-manager',
            }),
        ]);

        expect(sold).toMatchObject({
            itemId: 'v',
            kind: 'item',
            discount: { percent: '10' },
            note: 'Gift',
            listPrice: money('USD', 1200),
            approvedBy: 'm-manager',
        });
    });
});

describe('saleLinesOf packs', () => {
    it('carries the pack sold, so a refund or void returns the right units (ADR 0026)', () => {
        expect(saleLinesOf([line({ packId: 'p-crate' })])[0]?.packId).toBe(
            'p-crate',
        );
        expect(saleLinesOf([line({})])[0]).not.toHaveProperty('packId');
    });
});

describe('cartTotals', () => {
    it('gives the cart discount to the items, never to a surcharge line', () => {
        const totals = cartTotals(
            [
                ...saleLinesOf([line({})]),
                {
                    itemId: null,
                    kind: 'surcharge',
                    name: 'EcoCash surcharge',
                    unitPrice: money('USD', 30),
                    quantity: '1',
                    taxCategory: standard,
                    priceIncludesTax: true,
                },
            ],
            terms,
            { fixed: money('USD', 100) },
        );

        expect(totals.lines.map((l) => l.cartDiscount.minor)).toEqual([100, 0]);
        expect(totals.total).toEqual(money('USD', 930));
    });
});

describe('lineAmounts', () => {
    it('is the line before and after its own discount, from the kernel', () => {
        expect(
            lineAmounts(
                line({
                    quantity: '1.5',
                    unit: 'kg',
                    discount: { percent: '10' },
                }),
                terms,
            ),
        ).toEqual({
            gross: money('USD', 1500),
            discount: money('USD', 150),
            amount: money('USD', 1350),
        });
    });
});

describe('methodDiscountSaleLines', () => {
    it('makes one negative tax-inclusive line per VAT category', () => {
        const cart = [
            line({}),
            line({
                key: 'm:',
                variantId: 'm',
                taxCategory: zero,
                unitPrice: money('USD', 400),
            }),
        ];
        const lines = methodDiscountSaleLines(
            money('USD', -50),
            cart,
            cartTotals(saleLinesOf(cart), terms),
            'EcoCash discount',
        );

        expect(lines).toEqual([
            {
                itemId: null,
                kind: 'method_discount',
                name: 'EcoCash discount',
                unitPrice: money('USD', -36),
                quantity: '1',
                taxCategory: standard,
                priceIncludesTax: true,
            },
            {
                itemId: null,
                kind: 'method_discount',
                name: 'EcoCash discount',
                unitPrice: money('USD', -14),
                quantity: '1',
                taxCategory: zero,
                priceIncludesTax: true,
            },
        ]);
    });
});
