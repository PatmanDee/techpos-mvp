<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * Prices in another currency (CUR-04, CUR-05, ADR 0018).
 */
final class Pricing
{
    /**
     * Converts a base price at the current shop rate and rounds it to the
     * shop's price step for that currency (e.g. ZWG 0.50), or to the minor
     * unit when there is no step. A price above zero never becomes free: it
     * is at least one step (or one minor unit).
     */
    public static function derive(
        Money $basePrice,
        ExchangeRates $rates,
        Currency|string $currency,
        ?Money $step = null,
        RoundingDirection $direction = RoundingDirection::Nearest,
    ): Money {
        $currency = is_string($currency) ? Currency::of($currency) : $currency;
        $step ??= Money::ofMinor(1, $currency);

        $price = Rounding::toIncrement($rates->exactIn($basePrice, $currency), $step, $direction);

        return $basePrice->isPositive() && $price->isZero() ? $step : $price;
    }

    /**
     * The price a till uses for a price level and currency (PRD-09, CUR-04):
     *
     * 1. a price typed for that level and currency;
     * 2. with derived pricing, the level's base-currency price worked out at
     *    the rate and rounded to the currency's step;
     * 3. otherwise the Retail level, by the same two rules.
     *
     * Null when the item cannot be sold in that currency: fixed pricing
     * without a typed price, or derived pricing without a rate.
     *
     * @param  array<string, array<string, Money>>  $prices  Typed prices by level, then ISO code.
     * @param  array<string, PriceStep>  $steps  Price steps by ISO code.
     */
    public static function lookup(
        array $prices,
        string $level,
        string $currency,
        string $retailLevel,
        PricingMode $mode,
        ExchangeRates $rates,
        array $steps = [],
    ): ?FoundPrice {
        $found = self::atLevel($prices, $level, $currency, $mode, $rates, $steps);

        if ($found !== null || $level === $retailLevel) {
            return $found;
        }

        return self::atLevel($prices, $retailLevel, $currency, $mode, $rates, $steps);
    }

    /**
     * The typed prices a shop sells at (LOC-01, ADR 0021): the shop's own
     * price for a level and currency replaces the business's for that same
     * level and currency; every other business price stays. Pass the result
     * to lookup or lookupPack, whose rules do not change: a price worked out
     * from the base currency starts from the shop's base price when it has
     * one, and a business price typed in another currency still wins over a
     * worked-out one.
     *
     * @param  array<string, array<string, Money>>  $prices  The business's typed prices by level, then ISO code.
     * @param  array<string, array<string, Money>>  $shopPrices  The shop's typed prices by level, then ISO code.
     * @return array<string, array<string, Money>>
     */
    public static function withShopPrices(array $prices, array $shopPrices): array
    {
        foreach ($shopPrices as $level => $byCurrency) {
            foreach ($byCurrency as $currency => $price) {
                $prices[$level][$currency] = $price;
            }
        }

        return $prices;
    }

    /**
     * A price for a pack of `factor` units (PRD-03, ADR 0020): the unit
     * price times the factor, rounded half up once. Also the cost of a pack.
     */
    public static function forPack(Money $unitPrice, string|BigDecimal $factor): Money
    {
        return Rounding::toMinor(Rounding::exact($unitPrice)->multipliedBy($factor), $unitPrice->getCurrency());
    }

    /**
     * The price a till uses for a pack (PRD-03, ADR 0020):
     *
     * 1. the pack's own prices, by the same rules as any item (lookup);
     * 2. when the pack has none in that currency, the single's price for
     *    the level and currency times the factor, rounded half up.
     *
     * Null when neither can be sold in that currency.
     *
     * @param  array<string, array<string, Money>>  $packPrices  The pack's typed prices by level, then ISO code.
     * @param  array<string, array<string, Money>>  $prices  The single's typed prices by level, then ISO code.
     * @param  array<string, PriceStep>  $steps
     */
    public static function lookupPack(
        array $packPrices,
        array $prices,
        string|BigDecimal $factor,
        string $level,
        string $currency,
        string $retailLevel,
        PricingMode $mode,
        ExchangeRates $rates,
        array $steps = [],
    ): ?FoundPrice {
        $own = self::lookup($packPrices, $level, $currency, $retailLevel, $mode, $rates, $steps);

        if ($own !== null) {
            return $own;
        }

        $single = self::lookup($prices, $level, $currency, $retailLevel, $mode, $rates, $steps);

        return $single === null ? null : new FoundPrice(self::forPack($single->price, $factor), $single->level, true);
    }

    /**
     * The one price a till charges (ADR 0025): the shop's prices laid over
     * the business's (withShopPrices), then lookup for a single or
     * lookupPack for a pack, worked out from the base currency and rounded
     * to the price step under derived pricing. Null when it cannot be sold
     * in that currency, or has no price at all (an open-price item). The
     * TypeScript tillPrice mirrors it; cases in test-vectors/till-prices.json.
     *
     * @param  array<string, array<string, Money>>  $prices  The business's typed prices by level, then ISO code.
     * @param  array<string, array<string, Money>>  $shopPrices  The till's shop's typed prices.
     * @param  array{prices: array<string, array<string, Money>>, shop_prices: array<string, array<string, Money>>, factor: string}|null  $pack
     * @param  array<string, PriceStep>  $steps
     */
    public static function forTill(
        array $prices,
        array $shopPrices,
        ?array $pack,
        string $level,
        string $currency,
        string $retailLevel,
        PricingMode $mode,
        ExchangeRates $rates,
        array $steps = [],
    ): ?FoundPrice {
        $singles = self::withShopPrices($prices, $shopPrices);

        return $pack === null
            ? self::lookup($singles, $level, $currency, $retailLevel, $mode, $rates, $steps)
            : self::lookupPack(
                self::withShopPrices($pack['prices'], $pack['shop_prices']),
                $singles,
                $pack['factor'],
                $level,
                $currency,
                $retailLevel,
                $mode,
                $rates,
                $steps,
            );
    }

    /**
     * @param  array<string, array<string, Money>>  $prices
     * @param  array<string, PriceStep>  $steps
     */
    private static function atLevel(array $prices, string $level, string $currency, PricingMode $mode, ExchangeRates $rates, array $steps): ?FoundPrice
    {
        $typed = $prices[$level][$currency] ?? null;

        if ($typed !== null) {
            return new FoundPrice($typed, $level, false);
        }

        $base = $rates->base->getCurrencyCode();
        $basePrice = $prices[$level][$base] ?? null;

        if ($mode !== PricingMode::Derived || $currency === $base || $basePrice === null || ! $rates->supports($currency)) {
            return null;
        }

        $step = $steps[$currency] ?? null;
        $price = $step === null
            ? self::derive($basePrice, $rates, $currency)
            : self::derive($basePrice, $rates, $currency, $step->step, $step->direction);

        return new FoundPrice($price, $level, true);
    }
}
