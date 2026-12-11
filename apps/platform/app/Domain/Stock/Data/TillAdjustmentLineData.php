<?php

namespace App\Domain\Stock\Data;

/**
 * One line of a till's adjustment: the till's id for it, the variant and
 * the signed change in base units as a decimal string (below zero takes
 * stock out). A till never sends a count.
 */
final readonly class TillAdjustmentLineData
{
    public function __construct(
        public string $id,
        public int $position,
        public string $variantId,
        public string $quantity,
    ) {}
}
