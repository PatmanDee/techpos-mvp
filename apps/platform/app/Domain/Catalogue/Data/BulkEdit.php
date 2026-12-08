<?php

namespace App\Domain\Catalogue\Data;

/**
 * A bulk edit of products (PRD-14, ADR 0021): the products, and a new
 * category (null clears it) and/or a price change.
 */
final readonly class BulkEdit
{
    /**
     * @param  list<string>  $productIds  Active products of the current business.
     */
    public function __construct(
        public array $productIds,
        public bool $changeCategory,
        public ?string $categoryId,
        public ?BulkPriceChange $price,
    ) {}
}
