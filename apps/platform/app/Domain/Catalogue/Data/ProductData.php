<?php

namespace App\Domain\Catalogue\Data;

use App\Domain\Tax\TaxCategory;

/**
 * A product as the product form sends it (PRD-01). The variants listed are
 * the ones the product keeps; any other is archived. The tile (PRD-15) is a
 * palette colour or null, a shape, and whether to show the first image.
 */
final readonly class ProductData
{
    /**
     * @param  list<VariantData>  $variants
     */
    public function __construct(
        public string $name,
        public ?string $categoryId,
        public ?string $description,
        public TaxCategory $taxCategory,
        public bool $availableForSale,
        public array $variants,
        public ?string $tileColour = null,
        public string $tileShape = 'square',
        public bool $tileImage = false,
    ) {}
}
