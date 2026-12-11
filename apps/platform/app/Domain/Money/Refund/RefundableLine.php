<?php

namespace App\Domain\Money\Refund;

use Brick\Math\BigDecimal;
use Brick\Money\Money;

/**
 * A line of the original sale as stored: what the customer paid for it and
 * the VAT in that. An adjustment (method surcharge or method discount) is
 * never picked; it comes back with the goods.
 */
final readonly class RefundableLine
{
    private function __construct(
        public string $id,
        public bool $adjustment,
        public BigDecimal $quantity,
        public Money $total,
        public Money $tax,
    ) {}

    public static function of(string $id, bool $adjustment, BigDecimal|string $quantity, Money $total, Money $tax): self
    {
        return new self($id, $adjustment, BigDecimal::of($quantity), $total, $tax);
    }
}
