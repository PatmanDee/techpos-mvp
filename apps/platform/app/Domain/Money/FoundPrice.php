<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * The result of Pricing::lookup: the price, the level it came from (the
 * one asked for, or Retail) and whether it was worked out from the base
 * currency rather than typed.
 */
final readonly class FoundPrice
{
    public function __construct(
        public Money $price,
        public string $level,
        public bool $derived,
    ) {}
}
