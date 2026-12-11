<?php

namespace App\Domain\Stock;

use Brick\Math\BigDecimal;

/**
 * Stock quantities as people read them: base units without trailing zeros
 * ("12", "1.5", "-3"), as decimal strings, never floats.
 */
final class Quantity
{
    public static function show(string|BigDecimal $quantity): string
    {
        $value = BigDecimal::of($quantity)->strippedOfTrailingZeros();

        return $value->isZero() ? '0' : (string) $value;
    }
}
