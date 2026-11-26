<?php

namespace App\Domain\Money\Cart;

use Brick\Money\Money;

/**
 * The totals of a cart. Every total equals the sum of the matching line
 * values exactly.
 */
final readonly class CartTotals
{
    /**
     * @param  list<LineTotals>  $lines
     * @param  array<string, Money>  $taxByCategory  Keyed by tax category code; empty when tax is off.
     */
    public function __construct(
        public array $lines,
        public Money $subtotal,
        public Money $discountTotal,
        public Money $taxTotal,
        public Money $total,
        public array $taxByCategory,
    ) {}
}
