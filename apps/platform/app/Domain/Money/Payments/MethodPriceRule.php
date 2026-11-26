<?php

namespace App\Domain\Money\Payments;

use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A price-per-payment-method rule (CUR-09): a surcharge or discount as a
 * percentage, optionally plus a fixed amount in the sale currency.
 */
final readonly class MethodPriceRule
{
    private function __construct(
        public BigDecimal $percent,
        public ?Money $fixed,
        public bool $isDiscount,
    ) {}

    public static function surcharge(string|BigDecimal $percent, ?Money $fixed = null): self
    {
        return self::make($percent, $fixed, false);
    }

    public static function discount(string|BigDecimal $percent, ?Money $fixed = null): self
    {
        return self::make($percent, $fixed, true);
    }

    private static function make(string|BigDecimal $percent, ?Money $fixed, bool $isDiscount): self
    {
        $percent = BigDecimal::of($percent);

        if ($percent->isNegative() || ($fixed !== null && $fixed->isNegative())) {
            throw new InvalidArgumentException('Method price percentages and amounts cannot be negative.');
        }

        return new self($percent, $fixed, $isDiscount);
    }
}
