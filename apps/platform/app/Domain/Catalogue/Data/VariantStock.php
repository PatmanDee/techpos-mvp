<?php

namespace App\Domain\Catalogue\Data;

/**
 * A variant's stock settings as the product form sends them (INV-05,
 * ADR 0027): whether it keeps stock, and the level in base units at or
 * below which it is low (null for none).
 */
final readonly class VariantStock
{
    public function __construct(
        public bool $track,
        public ?string $lowStockAt,
    ) {}
}
