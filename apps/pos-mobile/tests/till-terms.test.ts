import { money } from '@pos/core';
import { expect, it } from 'vite-plus/test';
import { priceOf } from '../src/catalogue/prices';
import { tillFrom, type BusinessCurrencyRow } from '../src/till/terms';

/*
| ADR 0025 section 7: the till builds its prices, rates and cash rules from
| the synced rows alone, so it sells offline.
*/

const currency = (
    code: string,
    overrides: Partial<BusinessCurrencyRow> = {},
): BusinessCurrencyRow => ({
    currency: code,
    smallest_cash_minor: 100,
    price_step_minor: null,
    price_rounding: null,
    archived_at: null,
    position: 0,
    ...overrides,
});

const business = {
    name: 'Mbare Hardware',
    trading_name: null,
    base_currency: 'USD',
    pricing_mode: 'derived',
    prices_include_tax: 1,
    change_rounding: 'up',
};

function till(at: Date) {
    return tillFrom({
        business,
        currencies: [
            currency('USD', { position: 0, smallest_cash_minor: 100 }),
            currency('ZWG', {
                position: 1,
                price_step_minor: 50,
                price_rounding: 'nearest',
            }),
            currency('ZAR', { position: 2, smallest_cash_minor: 1000 }),
            currency('BWP', {
                position: 3,
                archived_at: '2026-12-01T00:00:00Z',
            }),
        ],
        rates: [
            {
                store_id: null,
                currency: 'ZWG',
                rate: '40.000000',
                effective_at: '2026-12-09T05:00:00Z',
                seq: 1,
            },
            {
                store_id: 'shop-a',
                currency: 'ZWG',
                rate: '41.000000',
                effective_at: '2026-12-09T10:00:00Z',
                seq: 2,
            },
            {
                store_id: null,
                currency: 'BWP',
                rate: '13.000000',
                effective_at: '2026-12-09T05:00:00Z',
                seq: 3,
            },
        ],
        levels: [{ id: 'lvl-r', key: 'retail' }],
        prices: [
            {
                variant_id: 'v1',
                pack_id: null,
                price_level_id: 'lvl-r',
                store_id: null,
                currency: 'USD',
                price_minor: 260,
            },
        ],
        storeId: 'shop-a',
        at,
    });
}

it('takes only accepted currencies that have a rate, base first', () => {
    expect(till(new Date(Date.UTC(2026, 11, 9, 8))).currencies).toEqual([
        'USD',
        'ZWG',
    ]);
});

it('switches to a scheduled shop rate on time, offline', () => {
    const before = till(new Date(Date.UTC(2026, 11, 9, 9, 59)));
    const after = till(new Date(Date.UTC(2026, 11, 9, 10, 0)));

    expect(before.terms.rates.rateText('ZWG')).toBe('40');
    expect(after.terms.rates.rateText('ZWG')).toBe('41');
    expect(priceOf(after.pricing, 'v1', null, 'ZWG')?.price).toEqual(
        money('ZWG', 10650),
    );
});

it('settles with the business rules', () => {
    const { terms } = till(new Date(Date.UTC(2026, 11, 9, 8)));

    expect(terms).toMatchObject({
        currency: 'USD',
        pricesIncludeTax: true,
        changeRounding: 'up',
        cash: { USD: 100, ZWG: 100, ZAR: 1000 },
    });
});

it('sells in USD with fixed prices before the business row arrives', () => {
    const fresh = tillFrom({
        business: undefined,
        currencies: [],
        rates: [],
        levels: [],
        prices: [],
        storeId: 'shop-a',
        at: new Date(),
    });

    expect(fresh.currencies).toEqual(['USD']);
    expect(fresh.pricing.mode).toBe('fixed');
});
