<?php

namespace App\Domain\Money;

use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * Prices derived from the base currency (CUR-04 mode b, CUR-05).
 */
final class Pricing
{
    /**
     * Converts a base price at the current shop rate and rounds it to the
     * shop's price step for that currency (e.g. ZWG 0.50), or to the minor
     * unit when there is no step.
     */
    public static function derive(
        Money $basePrice,
        ExchangeRates $rates,
        Currency|string $currency,
        ?Money $step = null,
        RoundingDirection $direction = RoundingDirection::Nearest,
    ): Money {
        $currency = is_string($currency) ? Currency::of($currency) : $currency;

        return Rounding::toIncrement(
            $rates->exactIn($basePrice, $currency),
            $step ?? Money::ofMinor(1, $currency),
            $direction,
        );
    }
}
