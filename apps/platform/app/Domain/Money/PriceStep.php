<?php

namespace App\Domain\Money;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * CUR-05: the step a worked-out price in one currency is rounded to (for
 * example ZWG 0.50) and the direction.
 */
final readonly class PriceStep
{
    public function __construct(
        public Money $step,
        public RoundingDirection $direction = RoundingDirection::Nearest,
    ) {
        if (! $step->isPositive()) {
            throw new InvalidArgumentException('A price step must be above zero.');
        }
    }
}
