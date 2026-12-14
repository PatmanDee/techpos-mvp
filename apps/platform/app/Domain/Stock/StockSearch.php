<?php

namespace App\Domain\Stock;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Tenancy\Models\Store;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The stock levels list (INV-01, INV-05, INV-06, LOC-03, ADR 0027): every
 * active variant that keeps stock, with its level in one shop or all shops
 * together, filtered and sorted on the server, and the figures above it.
 * Reads the current business.
 *
 * A level's status, worst first:
 * - below zero: under 0 (stock sold that was never recorded in);
 * - out: 0, or never moved in the shop;
 * - low: above 0 and at or below the variant's low-stock level.
 */
final class StockSearch
{
    /** The columns the list sorts by; the first is the default. */
    public const array SORTS = ['name', 'sku', 'on_hand', 'last_moved'];

    /** The statuses the list filters by. */
    public const array STATUSES = ['below_zero', 'out', 'low'];

    /**
     * Not a filter on the list: below zero, out or low together, the items
     * worth ordering (SUP-09).
     */
    public const string TO_ORDER = 'to_order';

    private const string LOW = 'product_variants.low_stock_at is not null and coalesce(levels.quantity, 0) > 0 and coalesce(levels.quantity, 0) <= product_variants.low_stock_at';

    /**
     * Variants whose product name or variant name contains the text, whose
     * SKU starts with it, or that have a barcode equal to it (packs'
     * barcodes too).
     *
     * @param  Builder<ProductVariant>  $query
     * @return Builder<ProductVariant>
     */
    public static function matching(Builder $query, string $q): Builder
    {
        $q = trim($q);

        if ($q === '') {
            return $query;
        }

        $like = '%'.self::escaped($q).'%';

        return $query->where(fn (Builder $inner) => $inner
            ->whereHas('product', fn (Builder $product) => $product->where('name', 'ilike', $like))
            ->orWhere('product_variants.name', 'ilike', $like)
            ->orWhere('product_variants.sku', 'ilike', self::escaped($q).'%')
            ->orWhereExists(fn (QueryBuilder $barcode) => $barcode
                ->from('variant_barcodes')
                ->whereColumn('variant_barcodes.variant_id', 'product_variants.id')
                ->where('variant_barcodes.barcode', $q)));
    }

    /**
     * The list: variants with `product_name`, `on_hand` and `last_moved_at`
     * selected.
     *
     * @return Builder<ProductVariant>
     */
    public static function query(?string $storeId, string $q = '', ?string $categoryId = null, ?string $status = null): Builder
    {
        $query = self::base($storeId)
            ->with('product.category')
            ->select('product_variants.*', 'products.name as product_name', DB::raw('coalesce(levels.quantity, 0) as on_hand'), 'levels.last_moved_at');

        self::matching($query, $q);

        if ($categoryId !== null && Str::isUuid($categoryId)) {
            $query->where('products.category_id', $categoryId);
        }

        match ($status) {
            'below_zero' => $query->whereRaw('coalesce(levels.quantity, 0) < 0'),
            'out' => $query->whereRaw('coalesce(levels.quantity, 0) = 0'),
            'low' => $query->whereRaw(self::LOW),
            // SUP-09: anything to order, whatever its status.
            self::TO_ORDER => $query->whereRaw('(coalesce(levels.quantity, 0) <= 0 or ('.self::LOW.'))'),
            default => null,
        };

        return $query;
    }

    /**
     * @param  Builder<ProductVariant>  $query
     * @return Builder<ProductVariant>
     */
    public static function sorted(Builder $query, string $key, bool $descending): Builder
    {
        $direction = $descending ? 'desc' : 'asc';

        match ($key) {
            'sku' => $query->orderBy('product_variants.sku', $direction),
            'on_hand' => $query->orderByRaw('coalesce(levels.quantity, 0) '.$direction),
            'last_moved' => $query->orderByRaw('levels.last_moved_at '.$direction.' nulls last'),
            default => $query->orderBy('products.name', $direction)->orderBy('product_variants.position', $direction),
        };

        return $query->orderBy('products.name')->orderBy('product_variants.id', $direction);
    }

    /**
     * The figures above the list, for the shop or all shops, whatever the
     * filters: items that keep stock, and how many are low, out or below
     * zero. One query.
     *
     * @return array{items: int, low: int, out: int, below_zero: int}
     */
    public static function counts(?string $storeId): array
    {
        $row = self::base($storeId)->toBase()->selectRaw(
            'count(*) as items,'
            .' count(*) filter (where '.self::LOW.') as low,'
            .' count(*) filter (where coalesce(levels.quantity, 0) = 0) as out,'
            .' count(*) filter (where coalesce(levels.quantity, 0) < 0) as below_zero',
        )->first();

        $count = fn (string $column): int => is_object($row) && is_numeric($row->{$column} ?? null) ? (int) $row->{$column} : 0;

        return ['items' => $count('items'), 'low' => $count('low'), 'out' => $count('out'), 'below_zero' => $count('below_zero')];
    }

    /**
     * Items that need attention in any shop (the badge and the bell):
     * how many are below zero, and how many are at or below their low-stock
     * level without being below zero. Counted by item, not by shop.
     *
     * @return array{below_zero: int, low: int}
     */
    public static function attention(): array
    {
        $row = StockLevel::query()->toBase()
            ->join('product_variants', 'product_variants.id', '=', 'stock_levels.variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('stores', 'stores.id', '=', 'stock_levels.store_id')
            ->where('product_variants.track_stock', true)
            ->whereNull('product_variants.archived_at')
            ->whereNull('products.archived_at')
            ->whereNull('stores.archived_at')
            ->selectRaw(
                'count(distinct stock_levels.variant_id) filter (where stock_levels.quantity < 0) as below_zero,'
                .' count(distinct stock_levels.variant_id) filter (where stock_levels.quantity >= 0'
                .' and product_variants.low_stock_at is not null and stock_levels.quantity <= product_variants.low_stock_at) as low',
            )->first();

        $count = fn (string $column): int => is_object($row) && is_numeric($row->{$column} ?? null) ? (int) $row->{$column} : 0;

        return ['below_zero' => $count('below_zero'), 'low' => $count('low')];
    }

    /**
     * A level's status, as listed above, or null when there is stock above
     * the low-stock level (or none is set).
     */
    public static function status(string $onHand, ?string $lowStockAt): ?string
    {
        $level = BigDecimal::of($onHand);

        return match (true) {
            $level->isNegative() => 'below_zero',
            $level->isZero() => 'out',
            $lowStockAt !== null && $level->isLessThanOrEqualTo($lowStockAt) => 'low',
            default => null,
        };
    }

    /**
     * Active variants that keep stock, of active products, joined to their
     * level: in the shop, or summed over every shop.
     *
     * @return Builder<ProductVariant>
     */
    private static function base(?string $storeId): Builder
    {
        $levels = StockLevel::query()->toBase()
            ->when($storeId !== null, fn (QueryBuilder $query) => $query->where('store_id', $storeId))
            ->whereIn('store_id', Store::query()->whereNull('archived_at')->select('id'))
            ->groupBy('variant_id')
            ->selectRaw('variant_id, sum(quantity) as quantity, max(last_moved_at) as last_moved_at');

        return ProductVariant::query()
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->leftJoinSub($levels, 'levels', 'levels.variant_id', '=', 'product_variants.id')
            ->where('product_variants.track_stock', true)
            ->whereNull('product_variants.archived_at')
            ->whereNull('products.archived_at');
    }

    /**
     * The text with LIKE's wildcards taken literally.
     */
    private static function escaped(string $text): string
    {
        return addcslashes($text, '\\%_');
    }
}
