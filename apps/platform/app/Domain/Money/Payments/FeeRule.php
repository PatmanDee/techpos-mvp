<?php

namespace App\Domain\Money\Payments;

use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A payment fee rule for one method and currency (PAY-12): a percentage
 * plus an optional fixed amount in the tender currency. Rates such as IMTT
 * are configuration, never code.
 */
final readonly class FeeRule
{
    private function __construct(
        public BigDecimal $percent,
        public ?Money $fixed,
    ) {}

    public static function of(string|BigDecimal $percent, ?Money $fixed = null): self
    {
        $percent = BigDecimal::of($percent);

        if ($percent->isNegative() || ($fixed !== null && $fixed->isNegative())) {
            throw new InvalidArgumentException('Fee percentages and amounts cannot be negative.');
        }

        return new self($percent, $fixed);
    }
}
