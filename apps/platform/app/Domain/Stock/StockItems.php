<?php

namespace App\Domain\Stock;

use App\Domain\Catalogue\Models\ProductVariant;

/**
 * How a stocked item is named on stock pages: the product's name, and the
 * variant's after it when the product has several ("T-shirt · Large").
 * Needs the variant's product loaded.
 */
final class StockItems
{
    public static function name(ProductVariant $variant): string
    {
        return $variant->name === null || $variant->name === ''
            ? $variant->product->name
            : $variant->product->name.' · '.$variant->name;
    }
}
