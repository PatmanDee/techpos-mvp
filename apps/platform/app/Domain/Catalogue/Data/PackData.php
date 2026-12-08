<?php

namespace App\Domain\Catalogue\Data;

use Brick\Money\Money;

/**
 * A pack as the product form sends it (PRD-03, ADR 0020). A null id is a
 * new pack. The factor is a decimal string of base units. Prices are keyed
 * by price level id, then currency; a missing price means the pack sells
 * at the single price times the factor.
 */
final readonly class PackData
{
    /**
     * @param  list<string>  $barcodes
     * @param  array<string, array<string, Money>>  $prices
     * @param  array<string, array<string, array<string, Money>>>  $shopPrices  LOC-01: by shop id, then level id, then ISO code.
     */
    public function __construct(
        public ?string $id,
        public string $name,
        public string $factor,
        public bool $sold,
        public bool $bought,
        public array $barcodes,
        public array $prices,
        public array $shopPrices = [],
    ) {}
}
