<?php

namespace App\Domain\Money\Cart;

use Brick\Money\Money;

/**
 * The money breakdown of one line, all in the sale currency.
 */
final readonly class LineTotals
{
    public function __construct(
        public string $id,
        /** Unit price x quantity, rounded half up, before discounts. */
        public Money $gross,
        public Money $lineDiscount,
        /** This line's share of the cart discount. */
        public Money $cartDiscount,
        /** Gross minus both discounts, in the price's own tax terms. */
        public Money $amount,
        /** This line's share of its category's tax. */
        public Money $tax,
        /** What the customer pays for this line. */
        public Money $total,
    ) {}
}
