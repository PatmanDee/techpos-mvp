<?php

namespace App\Domain\Money\Refund;

use Brick\Money\Money;

/**
 * A refund worked out: its lines in the sale's order, and their sums.
 */
final readonly class RefundTotals
{
    /**
     * @param  list<RefundedLine>  $lines
     */
    public function __construct(
        public array $lines,
        public Money $total,
        public Money $tax,
    ) {}
}
