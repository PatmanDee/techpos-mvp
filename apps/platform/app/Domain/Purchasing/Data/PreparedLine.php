<?php

namespace App\Domain\Purchasing\Data;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use Brick\Math\BigDecimal;
use Brick\Money\Money;

/**
 * A received line checked and costed (ADR 0028): its item and pack, the
 * base units it adds, and what it cost in the receipt's currency and in the
 * base currency.
 */
final readonly class PreparedLine
{
    public function __construct(
        public ReceiptLineData $line,
        public ProductVariant $variant,
        public ?VariantPack $pack,
        public BigDecimal $factor,
        public BigDecimal $quantity,
        public BigDecimal $units,
        public Money $unitCost,
        public Money $total,
        public Money $totalInBase,
        public Money $unitCostInBase,
    ) {}
}
