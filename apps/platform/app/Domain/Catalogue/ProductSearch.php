<?php

namespace App\Domain\Catalogue;

use App\Domain\Catalogue\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The products list's filters (PRD-01, ADR 0017), in one place so that a
 * bulk edit of "every product matching" (PRD-14, ADR 0021) chooses exactly
 * the products the list shows: a name containing the text, or a SKU
 * starting with it, or a barcode equal to it; a category; archived or not.
 * Reads the current business.
 */
final class ProductSearch
{
    /**
     * @return Builder<Product>
     */
    public static function query(string $q, ?string $categoryId, bool $archived): Builder
    {
        $q = trim($q);

        return Product::query()
            ->when($archived, fn (Builder $query) => $query->whereNotNull('archived_at'), fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($categoryId !== null && Str::isUuid($categoryId), fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'ilike', '%'.self::escaped($q).'%')
                ->orWhereHas('variants', fn (Builder $variant) => $variant
                    ->where('sku', 'ilike', self::escaped($q).'%')
                    ->orWhereHas('barcodes', fn (Builder $barcode) => $barcode->where('barcode', $q)))))
            ->orderBy('name')
            ->orderBy('id');
    }

    /**
     * The text with LIKE's wildcards taken literally.
     */
    private static function escaped(string $text): string
    {
        return addcslashes($text, '\\%_');
    }
}
