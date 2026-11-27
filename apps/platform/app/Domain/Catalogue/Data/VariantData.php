<?php

namespace App\Domain\Catalogue\Data;

use Brick\Money\Money;

/**
 * A variant as the product form sends it (PRD-02). A null id is a new
 * variant; a null SKU gets the next automatic one. Prices are keyed by
 * price level id, then currency; a missing price means none.
 */
final readonly class VariantData
{
    /**
     * @param  list<string>  $barcodes
     * @param  array<string, array<string, Money>>  $prices
     */
    public function __construct(
        public ?string $id,
        public ?string $name,
        public ?string $sku,
        public array $barcodes,
        public ?Money $cost,
        public array $prices,
    ) {}
}
