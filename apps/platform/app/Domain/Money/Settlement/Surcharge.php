<?php

namespace App\Domain\Money\Settlement;

use Brick\Money\Money;

/**
 * A price-per-method adjustment added to the sale (CUR-09): positive for a
 * surcharge, negative for a method discount. Stored as its own
 * tax-inclusive sale line.
 */
final readonly class Surcharge
{
    public function __construct(
        public string $method,
        public Money $amount,
    ) {}
}
