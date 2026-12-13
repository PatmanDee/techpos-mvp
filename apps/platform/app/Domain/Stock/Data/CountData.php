<?php

namespace App\Domain\Stock\Data;

use App\Domain\Stock\CountKind;

/**
 * A stock count as the form sets it up (CNT-01, CNT-04, CNT-07, ADR 0029).
 * The id is made by the form (UUIDv7), so sending it again saves nothing
 * twice. Thresholds are in base units and base currency minor units.
 */
final readonly class CountData
{
    /**
     * @param  list<string>  $categoryIds
     * @param  list<string>  $supplierIds
     * @param  list<string>  $variantIds
     */
    public function __construct(
        public string $id,
        public string $storeId,
        public CountKind $kind,
        public array $categoryIds,
        public array $supplierIds,
        public array $variantIds,
        public int $size,
        public bool $blind,
        public ?string $recountOverQuantity,
        public ?int $recountOverValueMinor,
        public ?string $note,
    ) {}
}
