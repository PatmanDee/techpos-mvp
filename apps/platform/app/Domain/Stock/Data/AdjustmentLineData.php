<?php

namespace App\Domain\Stock\Data;

use App\Domain\Stock\AdjustmentMode;

/**
 * One line of an adjustment as sent: the variant, how it changes and the
 * quantity in base units, a decimal string at or above zero.
 */
final readonly class AdjustmentLineData
{
    public function __construct(
        public string $variantId,
        public AdjustmentMode $mode,
        public string $quantity,
    ) {}
}
