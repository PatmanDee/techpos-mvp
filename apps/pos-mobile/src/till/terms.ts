import {
    ratesInForce,
    type ExchangeRates,
    type PricingMode,
    type RoundingDirection,
} from '@pos/core';
import {
    priceSteps,
    priceTables,
    type PriceRow,
    type Pricing,
} from '../catalogue/prices';
import { FALLBACK_BASE_CURRENCY } from '../config';
import type { SaleTerms } from '../sale';

/**
 * Everything the till needs to price and settle a sale, worked out from the
 * synced rows (ADR 0018, ADR 0021, ADR 0025). Pure, so it is tested on Node.
 */
export type BusinessRow = {
    name: string | null;
    trading_name: string | null;
    base_currency: string | null;
    pricing_mode: string | null;
    prices_include_tax: number | null;
    change_rounding: string | null;
};

export type BusinessCurrencyRow = {
    currency: string;
    smallest_cash_minor: number | null;
    price_step_minor: number | null;
    price_rounding: string | null;
    archived_at: string | null;
    position: number | null;
};

export type ExchangeRateRow = {
    store_id: string | null;
    currency: string;
    rate: string | null;
    effective_at: string;
    seq: number;
};

export type LevelRow = { id: string; key: string | null };

export type Till = {
    terms: SaleTerms;
    pricing: Pricing;
    /** Accepted currencies, base first, in the business's order. */
    currencies: string[];
};

const DIRECTIONS: readonly RoundingDirection[] = ['nearest', 'up', 'down'];

export function tillFrom(input: {
    business: BusinessRow | undefined;
    currencies: readonly BusinessCurrencyRow[];
    rates: readonly ExchangeRateRow[];
    levels: readonly LevelRow[];
    prices: readonly PriceRow[];
    storeId: string;
    at: Date;
}): Till {
    const base = input.business?.base_currency ?? FALLBACK_BASE_CURRENCY;
    const accepted = input.currencies
        .filter((c) => c.archived_at === null)
        .sort((a, b) => (a.position ?? 0) - (b.position ?? 0));
    const codes = [
        base,
        ...accepted.map((c) => c.currency).filter((code) => code !== base),
    ];

    const rates: ExchangeRates = ratesInForce({
        base,
        currencies: codes,
        storeId: input.storeId,
        at: input.at,
        rows: input.rates.map((row) => ({
            storeId: row.store_id,
            currency: row.currency,
            rate: row.rate,
            effectiveAt: row.effective_at,
            seq: row.seq,
        })),
    });

    const cash: Record<string, number> = {};
    for (const row of accepted) {
        if (row.smallest_cash_minor !== null && row.smallest_cash_minor > 0) {
            cash[row.currency] = row.smallest_cash_minor;
        }
    }

    const levelKeys = new Map(
        input.levels.map((level) => [level.id, level.key ?? level.id]),
    );
    const mode: PricingMode =
        input.business?.pricing_mode === 'derived' ? 'derived' : 'fixed';

    return {
        terms: {
            currency: base,
            pricesIncludeTax: (input.business?.prices_include_tax ?? 1) === 1,
            rates,
            cash,
            changeRounding:
                DIRECTIONS.find((d) => d === input.business?.change_rounding) ??
                'up',
        },
        pricing: {
            mode,
            rates,
            steps: priceSteps(accepted),
            level: 'retail',
            retailLevel: 'retail',
            tables: priceTables(input.prices, levelKeys, input.storeId),
        },
        // Only currencies with a rate can be taken at the till.
        currencies: codes.filter((code) => rates.supports(code)),
    };
}
