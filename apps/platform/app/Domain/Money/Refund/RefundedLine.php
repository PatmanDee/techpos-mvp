<?php

namespace App\Domain\Money\Refund;

use Brick\Math\BigDecimal;
use Brick\Money\Money;

/**
 * What a refund gives back for one original line. An adjustment's quantity
 * is zero.
 */
final readonly class RefundedLine
{
    public function __construct(
        public string $id,
        public BigDecimal $quantity,
        public Money $total,
        public Money $tax,
    ) {}
}
