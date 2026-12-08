<?php

namespace App\Domain\Catalogue;

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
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
     * The columns the list sorts by (ADR 0024); the first is the default.
     */
    public const array SORTS = ['name', 'sku', 'category', 'status'];

    /**
     * Archived products only, active ones only, or (null) both, as the
     * navbar search wants (ADR 0024).
     *
     * @return Builder<Product>
     */
    public static function query(string $q, ?string $categoryId, ?bool $archived): Builder
    {
        $q = trim($q);

        return Product::query()
            ->when($archived === true, fn (Builder $query) => $query->whereNotNull('archived_at'))
            ->when($archived === false, fn (Builder $query) => $query->whereNull('archived_at'))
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
     * The search in another order: by name, by the first variant's SKU, by
     * category name (no category last, either way), or by status (not for
     * sale first). Names, then ids, break ties so pages never overlap.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public static function sorted(Builder $query, string $key, bool $descending): Builder
    {
        $direction = $descending ? 'desc' : 'asc';
        $query->reorder();

        match ($key) {
            'sku' => $query->orderBy(ProductVariant::query()
                ->select('sku')
                ->whereColumn('product_variants.product_id', 'products.id')
                ->whereNull('archived_at')
                ->orderBy('position')
                ->limit(1), $direction),
            'category' => $query
                ->orderByRaw('category_id is null')
                ->orderBy(Category::query()->select('name')->whereColumn('categories.id', 'products.category_id')->limit(1), $direction),
            'status' => $query->orderBy('available_for_sale', $direction),
            default => $query->orderBy('name', $direction),
        };

        if ($key !== 'name' && $key !== 'sku') {
            $query->orderBy('name');
        }

        return $query->orderBy('id', $direction);
    }

    /**
     * The business's products in figures for the list's summary: active,
     * active but not for sale, archived. One query.
     *
     * @return array{products: int, not_for_sale: int, archived: int}
     */
    public static function counts(): array
    {
        $row = Product::query()->toBase()->selectRaw(
            'count(*) filter (where archived_at is null) as products,'
            .' count(*) filter (where archived_at is null and not available_for_sale) as not_for_sale,'
            .' count(*) filter (where archived_at is not null) as archived',
        )->first();

        $count = fn (string $column): int => is_object($row) && is_numeric($row->{$column} ?? null) ? (int) $row->{$column} : 0;

        return ['products' => $count('products'), 'not_for_sale' => $count('not_for_sale'), 'archived' => $count('archived')];
    }

    /**
     * The text with LIKE's wildcards taken literally.
     */
    private static function escaped(string $text): string
    {
        return addcslashes($text, '\\%_');
    }
}
