<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Catalogue\Models\Product;

/**
 * What SaveProduct::save did: the product, whether it was new, the product
 * fields that changed and the counts of price, cost, variant, pack and
 * barcode changes.
 */
final readonly class SavedProduct
{
    /**
     * @param  list<string>  $changedFields
     * @param  array<string, int>  $counts
     */
    public function __construct(
        public Product $product,
        public bool $created,
        public array $changedFields,
        public array $counts,
    ) {}

    public function changed(): bool
    {
        return $this->created || $this->changedFields !== [] || array_sum($this->counts) > 0;
    }
}
