import {
    money,
    tillPrice,
    type ExchangeRates,
    type FoundPrice,
    type Money,
    type PriceStep,
    type PricingMode,
    type RoundingDirection,
    type TaxCategory,
} from '@pos/core';

/**
 * Turns the synced catalogue rows into what @pos/core's tillPrice takes
 * (ADR 0025 section 7). No money arithmetic here: every price comes from
 * tillPrice, the one function the server's Pricing::forTill mirrors.
 */
type Table = Record<string, Record<string, Money>>;

export type PriceRow = {
    variant_id: string;
    pack_id: string | null;
    price_level_id: string;
    store_id: string | null;
    currency: string;
    price_minor: number;
};

export type CurrencyRow = {
    currency: string;
    price_step_minor: number | null;
    price_rounding: string | null;
};

export type TaxRateRow = {
    category: string;
    rate_percent: string;
    effective_from: string;
};

export type PriceTables = ReadonlyMap<
    string,
    { prices: Table; shopPrices: Table }
>;

export type Pricing = {
    mode: PricingMode;
    rates: ExchangeRates;
    steps: Record<string, PriceStep>;
    level: string;
    retailLevel: string;
    tables: PriceTables;
};

/** Key of the prices of a single (pack null) or a pack. */
export function priceKey(variantId: string, packId: string | null): string {
    return `${variantId}:${packId ?? ''}`;
}

/**
 * Business prices and this shop's own, by variant or pack, then level key
 * (retail, wholesale, or the id of a custom level), then currency. Another
 * shop's rows never arrive (the stream filters them); they are ignored here
 * too.
 */
export function priceTables(
    rows: readonly PriceRow[],
    levelKeys: ReadonlyMap<string, string>,
    storeId: string,
): PriceTables {
    const tables = new Map<string, { prices: Table; shopPrices: Table }>();

    for (const row of rows) {
        if (row.store_id !== null && row.store_id !== storeId) {
            continue;
        }

        const key = priceKey(row.variant_id, row.pack_id);
        const level = levelKeys.get(row.price_level_id) ?? row.price_level_id;
        const entry = tables.get(key) ?? { prices: {}, shopPrices: {} };
        const table = row.store_id === null ? entry.prices : entry.shopPrices;

        table[level] = {
            ...table[level],
            [row.currency]: money(row.currency, row.price_minor),
        };
        tables.set(key, entry);
    }

    return tables;
}

const DIRECTIONS: readonly RoundingDirection[] = ['nearest', 'up', 'down'];

/** CUR-05: each currency's price step, for worked-out prices only. */
export function priceSteps(
    currencies: readonly CurrencyRow[],
): Record<string, PriceStep> {
    const steps: Record<string, PriceStep> = {};

    for (const row of currencies) {
        if (row.price_step_minor !== null && row.price_step_minor > 0) {
            const direction = DIRECTIONS.find((d) => d === row.price_rounding);

            steps[row.currency] = {
                step: money(row.currency, row.price_step_minor),
                direction: direction ?? 'nearest',
            };
        }
    }

    return steps;
}

/** The price a till charges for a single or a pack, in a currency. */
export function priceOf(
    pricing: Pricing,
    variantId: string,
    pack: { id: string; factor: string } | null,
    currency: string,
): FoundPrice | null {
    const none = { prices: {}, shopPrices: {} };
    const single = pricing.tables.get(priceKey(variantId, null)) ?? none;
    const own =
        pack === null
            ? null
            : (pricing.tables.get(priceKey(variantId, pack.id)) ?? none);

    return tillPrice({
        prices: single.prices,
        shopPrices: single.shopPrices,
        pack:
            pack === null || own === null
                ? null
                : {
                      prices: own.prices,
                      shopPrices: own.shopPrices,
                      factor: pack.factor,
                  },
        level: pricing.level,
        currency,
        retailLevel: pricing.retailLevel,
        mode: pricing.mode,
        rates: pricing.rates,
        steps: pricing.steps,
    });
}

/**
 * TAX-03: the VAT rate in force for a category on a day (YYYY-MM-DD, local),
 * stored on the sale line with its price. 0% when the business is not
 * registered for VAT, like the back office (ADR 0002, ADR 0017).
 */
export function taxCategory(
    category: string,
    rows: readonly TaxRateRow[],
    today: string,
    vatRegistered: boolean,
): TaxCategory | null {
    const inForce = rows
        .filter((r) => r.category === category && r.effective_from <= today)
        .sort((a, b) => b.effective_from.localeCompare(a.effective_from))[0];

    return inForce === undefined
        ? null
        : {
              code: category,
              rate: vatRegistered ? stripZeros(inForce.rate_percent) : '0',
          };
}

function stripZeros(decimal: string): string {
    return decimal.includes('.') ? decimal.replace(/\.?0+$/, '') : decimal;
}
