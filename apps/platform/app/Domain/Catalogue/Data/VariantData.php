<?php

namespace App\Domain\Catalogue\Data;

use App\Domain\Catalogue\Unit;
use Brick\Money\Money;

/**
 * A variant as the product form sends it (PRD-02). A null id is a new
 * variant; a null SKU gets the next automatic one. Prices are keyed by
 * price level id, then currency; a missing price means none. The unit, the
 * open-price flag and the packs come with Stage 3b (ADR 0020); the packs
 * listed are the ones the variant keeps, any other is archived. Stock
 * settings (ADR 0027) are null when the sender does not set them (a CSV
 * import), which keeps the variant's own.
 */
final readonly class VariantData
{
    /**
     * @param  list<string>  $barcodes
     * @param  array<string, array<string, Money>>  $prices
     * @param  list<PackData>  $packs
     * @param  array<string, array<string, array<string, Money>>>  $shopPrices  LOC-01: by shop id, then level id, then ISO code.
     */
    public function __construct(
        public ?string $id,
        public ?string $name,
        public ?string $sku,
        public array $barcodes,
        public ?Money $cost,
        public array $prices,
        public Unit $unit = Unit::Each,
        public bool $openPrice = false,
        public array $packs = [],
        public array $shopPrices = [],
        public ?VariantStock $stock = null,
    ) {}
}
