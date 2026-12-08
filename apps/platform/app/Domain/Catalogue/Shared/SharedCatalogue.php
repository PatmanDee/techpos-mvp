<?php

namespace App\Domain\Catalogue\Shared;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Shared\Models\SharedProduct;

/**
 * MIG-01, ADR 0023: what the product form shows for a barcode typed or
 * scanned, for the current business.
 *
 * - A barcode the business already uses names its product, so it is not
 *   added twice.
 * - Else a published entry prefills the name (brand, name and size) and the
 *   business's active category of the same name, whatever the case.
 * - Else nothing: unknown, rejected, or not a code the catalogue holds.
 */
final class SharedCatalogue
{
    /**
     * @return array{status: 'taken', product: array{id: string, name: string}}|array{status: 'found', name: string, category_id: string|null, category_name: string|null}|array{status: 'unknown'}
     */
    public function lookUp(string $barcode): array
    {
        $variantId = VariantBarcode::query()->where('barcode', $barcode)->value('variant_id');

        if (is_string($variantId)) {
            $product = Product::query()->whereKey(ProductVariant::query()->whereKey($variantId)->value('product_id'))->firstOrFail();

            return ['status' => 'taken', 'product' => ['id' => $product->id, 'name' => $product->name]];
        }

        $entry = Barcode::isShareable($barcode)
            ? SharedProduct::query()->where('barcode', $barcode)->where('status', SharedProductStatus::Published)->first()
            : null;

        if ($entry === null) {
            return ['status' => 'unknown'];
        }

        $categoryId = $entry->category_name === null ? null : Category::query()
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$entry->category_name])
            ->value('id');

        return [
            'status' => 'found',
            'name' => $entry->prefillName(),
            'category_id' => is_string($categoryId) ? $categoryId : null,
            'category_name' => $entry->category_name,
        ];
    }
}
