<?php

namespace App\Domain\Purchasing\Data;

/**
 * One item received: the quantity in purchase units (single units, or a
 * bought pack), and the cost of one purchase unit as a decimal string in
 * the receipt's currency.
 */
final readonly class ReceiptLineData
{
    public function __construct(
        public string $variantId,
        public ?string $packId,
        public string $quantity,
        public string $unitCost,
        public ?string $supplierCode = null,
    ) {}
}
