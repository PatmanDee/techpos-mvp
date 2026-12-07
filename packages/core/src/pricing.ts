import type { ExchangeRates } from './exchange-rates';
import { money, type Money } from './money';
import { toIncrement, type RoundingDirection } from './rounding';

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
