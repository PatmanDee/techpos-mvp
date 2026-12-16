import { ExchangeRates, money } from '@pos/core';
import { expect, it } from 'vite-plus/test';
import {
    priceOf,
    priceSteps,
    priceTables,
    taxCategory,
    type PriceRow,
    type Pricing,
} from '../src/catalogue/prices';

/*
| The synced rows become tillPrice's input (ADR 0025 section 7). The money
| rule itself is covered by test-vectors/till-prices.json in @pos/core.
*/

const levels = new Map([
    ['lvl-retail', 'retail'],
    ['lvl-wholesale', 'wholesale'],
]);

function row(overrides: Partial<PriceRow>): PriceRow {
    return {
        variant_id: 'v1',
        pack_id: null,
        price_level_id: 'lvl-retail',
        store_id: null,
        currency: 'USD',
        price_minor: 240,
        ...overrides,
    };
}

function pricing(rows: PriceRow[], overrides: Partial<Pricing> = {}): Pricing {
    return {
        mode: 'fixed',
        rates: ExchangeRates.of('USD', { ZWG: '40' }),
        steps: {},
        level: 'retail',
        retailLevel: 'retail',
        tables: priceTables(rows, levels, 'shop-a'),
        ...overrides,
    };
}

it("sells at this shop's price, never another shop's", () => {
    const p = pricing([
        row({}),
        row({ store_id: 'shop-a', price_minor: 260 }),
        row({ store_id: 'shop-b', price_minor: 990 }),
    ]);

    expect(priceOf(p, 'v1', null, 'USD')?.price).toEqual(money('USD', 260));
});

it('prices a pack from its own prices, else the single times the factor', () => {
    const p = pricing([row({}), row({ pack_id: 'case', price_minor: 2700 })]);

    expect(
        priceOf(p, 'v1', { id: 'case', factor: '12' }, 'USD')?.price,
    ).toEqual(money('USD', 2700));
    expect(priceOf(p, 'v1', { id: 'six', factor: '6' }, 'USD')?.price).toEqual(
        money('USD', 1440),
    );
});

it('works out a ZiG price at the rate and the price step under derived pricing', () => {
    const p = pricing([row({})], {
        mode: 'derived',
        steps: priceSteps([
            { currency: 'ZWG', price_step_minor: 50, price_rounding: 'up' },
            { currency: 'USD', price_step_minor: null, price_rounding: null },
        ]),
    });

    expect(priceOf(p, 'v1', null, 'ZWG')).toEqual({
        price: money('ZWG', 9600),
        level: 'retail',
        derived: true,
    });
});

it('has no price for an item without one', () => {
    expect(priceOf(pricing([]), 'v1', null, 'USD')).toBeNull();
});

it('takes the VAT rate in force on the day', () => {
    const rows = [
        {
            category: 'standard',
            rate_percent: '15.0000',
            effective_from: '2025-01-01',
        },
        {
            category: 'standard',
            rate_percent: '15.5000',
            effective_from: '2026-01-01',
        },
        {
            category: 'standard',
            rate_percent: '16.0000',
            effective_from: '2027-01-01',
        },
        {
            category: 'zero_rated',
            rate_percent: '0.0000',
            effective_from: '2026-01-01',
        },
    ];

    expect(taxCategory('standard', rows, '2026-12-09', true)).toEqual({
        code: 'standard',
        rate: '15.5',
    });
    expect(taxCategory('zero_rated', rows, '2026-12-09', true)).toEqual({
        code: 'zero_rated',
        rate: '0',
    });
    expect(taxCategory('exempt', rows, '2026-12-09', true)).toBeNull();
});

it('charges no VAT when the business is not registered for it (ADR 0002)', () => {
    const rows = [
        {
            category: 'standard',
            rate_percent: '15.5000',
            effective_from: '2026-01-01',
        },
    ];

    expect(taxCategory('standard', rows, '2026-12-09', false)).toEqual({
        code: 'standard',
        rate: '0',
    });
    expect(taxCategory('unknown', rows, '2026-12-09', false)).toBeNull();
});
