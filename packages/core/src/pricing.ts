import type { ExchangeRates } from './exchange-rates';
import { exact, money, type Money } from './money';
import { toIncrement, toMinor, type RoundingDirection } from './rounding';

/**
 * Prices in another currency (CUR-04, CUR-05, ADR 0018). Mirrors
 * App\Domain\Money\Pricing.
 */

/** CUR-04: (a) typed prices only, or (b) worked out from the base currency. */
export type PricingMode = 'fixed' | 'derived';

/** CUR-05: the step a worked-out price is rounded to, and the direction. */
export type PriceStep = { step: Money; direction: RoundingDirection };

export type FoundPrice = { price: Money; level: string; derived: boolean };

/**
 * Converts a base price at the shop rate and rounds it to the price step
 * (or the minor unit). A price above zero never becomes free: it is at
 * least one step.
 */
export function derivePrice(
    basePrice: Money,
    rates: ExchangeRates,
    currency: string,
    step: Money | null = null,
    direction: RoundingDirection = 'nearest',
): Money {
    const increment = step ?? money(currency, 1);
    const price = toIncrement(
        rates.exactIn(basePrice, currency),
        increment,
        direction,
    );

    return basePrice.minor > 0 && price.minor === 0 ? increment : price;
}

/**
 * The price for a level and currency: a typed price, else (derived mode)
 * the level's base price worked out, else the Retail level by the same
 * rules. Null when the item cannot be sold in that currency.
 */
export function lookupPrice(input: {
    prices: Readonly<Record<string, Readonly<Record<string, Money>>>>;
    level: string;
    currency: string;
    retailLevel: string;
    mode: PricingMode;
    rates: ExchangeRates;
    steps?: Readonly<Record<string, PriceStep>>;
}): FoundPrice | null {
    const found = atLevel(input, input.level);

    if (found !== null || input.level === input.retailLevel) {
        return found;
    }

    return atLevel(input, input.retailLevel);
}

function atLevel(
    input: Parameters<typeof lookupPrice>[0],
    level: string,
): FoundPrice | null {
    const { prices, currency, mode, rates, steps = {} } = input;
    const typed = prices[level]?.[currency];

    if (typed !== undefined) {
        return { price: typed, level, derived: false };
    }

    const basePrice = prices[level]?.[rates.base];

    if (
        mode !== 'derived' ||
        currency === rates.base ||
        basePrice === undefined ||
        !rates.supports(currency)
    ) {
        return null;
    }

    const step = steps[currency];

    return {
        price: derivePrice(
            basePrice,
            rates,
            currency,
            step?.step ?? null,
            step?.direction ?? 'nearest',
        ),
        level,
        derived: true,
    };
}

/**
 * LOC-01, ADR 0021: the typed prices a shop sells at. The shop's own price
 * for a level and currency replaces the business's for that same level and
 * currency; every other business price stays. Pass the result to
 * lookupPrice or lookupPackPrice, whose rules do not change.
 */
export function withShopPrices(
    prices: Readonly<Record<string, Readonly<Record<string, Money>>>>,
    shopPrices: Readonly<Record<string, Readonly<Record<string, Money>>>>,
): Record<string, Record<string, Money>> {
    const merged: Record<string, Record<string, Money>> = {};

    for (const [level, byCurrency] of Object.entries(prices)) {
        merged[level] = { ...byCurrency };
    }

    for (const [level, byCurrency] of Object.entries(shopPrices)) {
        merged[level] = { ...merged[level], ...byCurrency };
    }

    return merged;
}

/** PRD-03, ADR 0020: a pack of `factor` units at the unit price, rounded half up once. Also the cost of a pack. */
export function packPrice(unitPrice: Money, factor: string): Money {
    return toMinor(exact(unitPrice).times(factor), unitPrice.currency);
}

/**
 * The price for a pack: its own prices by the same rules as any item, else
 * the single's price for the level and currency times the factor. Null
 * when neither can be sold in that currency.
 */
export function lookupPackPrice(input: {
    packPrices: Readonly<Record<string, Readonly<Record<string, Money>>>>;
    prices: Readonly<Record<string, Readonly<Record<string, Money>>>>;
    factor: string;
    level: string;
    currency: string;
    retailLevel: string;
    mode: PricingMode;
    rates: ExchangeRates;
    steps?: Readonly<Record<string, PriceStep>>;
}): FoundPrice | null {
    const { packPrices, prices, factor, ...rest } = input;
    const own = lookupPrice({ ...rest, prices: packPrices });

    if (own !== null) {
        return own;
    }

    const single = lookupPrice({ ...rest, prices });

    return single === null
        ? null
        : {
              price: packPrice(single.price, factor),
              level: single.level,
              derived: true,
          };
}

type PriceTable = Readonly<Record<string, Readonly<Record<string, Money>>>>;

/**
 * The one price a till charges (ADR 0025; mirrors Pricing::forTill, cases
 * in test-vectors/till-prices.json): the shop's prices laid over the
 * business's, then the single or pack lookup, worked out from the base
 * currency and rounded to the price step under derived pricing. Null when
 * the item cannot be sold in that currency, or has no price at all (an
 * open-price item: the till asks for one).
 */
export function tillPrice(input: {
    prices: PriceTable;
    shopPrices: PriceTable;
    pack: {
        prices: PriceTable;
        shopPrices: PriceTable;
        factor: string;
    } | null;
    level: string;
    currency: string;
    retailLevel: string;
    mode: PricingMode;
    rates: ExchangeRates;
    steps?: Readonly<Record<string, PriceStep>>;
}): FoundPrice | null {
    const { prices, shopPrices, pack, ...rest } = input;
    const singles = withShopPrices(prices, shopPrices);

    return pack === null
        ? lookupPrice({ ...rest, prices: singles })
        : lookupPackPrice({
              ...rest,
              prices: singles,
              packPrices: withShopPrices(pack.prices, pack.shopPrices),
              factor: pack.factor,
          });
}
