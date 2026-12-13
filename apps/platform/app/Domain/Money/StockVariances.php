<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * A stock count's differences at unit cost (CNT-06, ADR 0029): what was
 * found over the expected quantity (gains, zero or above), what was missing
 * (losses, zero or below) and the net, which is shrinkage when below zero.
 * Each is its own exact sum rounded once, so the net may differ from gains
 * plus losses by a cent.
 */
final readonly class StockVariances
{
    public function __construct(
        public Money $gains,
        public Money $losses,
        public Money $net,
    ) {}
}
