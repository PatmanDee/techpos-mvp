<?php

namespace App\Domain\Purchasing\Data;

/**
 * One item asked for (SUP-09): a decimal quantity in single units or in
 * one of the packs the item is bought in.
 */
final readonly class OrderLineData
{
    public function __construct(
        public string $variantId,
        public ?string $packId,
        public string $quantity,
    ) {}
}
