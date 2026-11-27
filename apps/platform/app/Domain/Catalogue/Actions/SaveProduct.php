<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Data\VariantData;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRD-01, PRD-02, PRD-09, PRD-10, ADR 0017: adds or changes a product with
 * its variants, SKUs, barcodes, cost and prices, in one transaction.
 *
 * - SKUs are unique in the business whatever the case; an empty one gets
 *   the next SKU-00001. Barcodes are unique in the business.
 * - Every price and cost change is a price history row with who made it.
 *   A cost is changed only by someone who may see costs.
 * - A variant left out is archived, never deleted, and its barcodes are
 *   freed for another variant.
 * - A business that is not VAT-registered keeps the standard category
 *   (TAX-01): it sees no tax settings.
 * - One audit entry for the product, and none when nothing changed.
 */
final readonly class SaveProduct
{
    public function __construct(
        private TenantContext $tenant,
        private Audit $audit,
    ) {}

    public function handle(?Product $product, ProductData $data, bool $mayChangeCosts): Product
    {
        $businessId = $this->tenant->requireBusinessId();

        return DB::transaction(function () use ($product, $data, $mayChangeCosts, $businessId): Product {
            // Serialises SKU numbering and the uniqueness checks per business.
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            $creating = $product === null;
            $product ??= new Product;
            $product->fill([
                'category_id' => $data->categoryId,
                'name' => $data->name,
                'description' => $data->description,
                'tax_category' => $business->vat_registered ? $data->taxCategory : TaxCategory::Standard,
                'available_for_sale' => $data->availableForSale,
            ]);
            $changedFields = $creating ? [] : array_keys($product->getDirty());
            $product->save();

            $existing = $creating
                ? new Collection
                : ProductVariant::query()->where('product_id', $product->id)->whereNull('archived_at')->with(['prices', 'barcodes'])->get()->keyBy('id');

            $counts = ['price_changes' => 0, 'cost_changes' => 0, 'variants_added' => 0, 'variants_changed' => 0, 'variants_archived' => 0];
            $kept = [];

            foreach ($data->variants as $index => $variant) {
                if ($variant->id !== null) {
                    if (! $existing->has($variant->id)) {
                        throw ValidationException::withMessages(["variants.{$index}.id" => __('This variant does not belong to this product.')]);
                    }

                    $kept[] = $variant->id;
                }
            }

            // Archive first, so a barcode moved to a new variant is free.
            foreach ($existing as $id => $old) {
                if (! in_array($id, $kept, true)) {
                    VariantBarcode::query()->where('variant_id', $old->id)->delete();
                    $old->forceFill(['archived_at' => now()])->save();
                    $counts['variants_archived']++;
                }
            }

            foreach ($data->variants as $index => $variant) {
                $current = $variant->id === null ? null : $existing->get($variant->id);
                $saved = $this->saveVariant($product, $current, $variant, $index, $mayChangeCosts, $business->base_currency, $counts);
                $this->syncBarcodes($saved, $variant->barcodes, $index);
            }

            if ($creating) {
                $this->audit->record('product.created', $product, after: [
                    'name' => $product->name,
                    'variants' => count($data->variants),
                ]);
            } elseif ($changedFields !== [] || array_sum($counts) > 0) {
                $this->audit->record('product.updated', $product, after: [
                    'fields' => $changedFields,
                    ...$counts,
                ]);
            }

            return $product;
        });
    }

    public function archive(Product $product): Product
    {
        if ($product->archived_at !== null) {
            return $product;
        }

        return DB::transaction(function () use ($product): Product {
            $product->forceFill(['archived_at' => now()])->save();
            $this->audit->record('product.archived', $product, after: ['name' => $product->name]);

            return $product;
        });
    }

    public function restore(Product $product): Product
    {
        if ($product->archived_at === null) {
            return $product;
        }

        return DB::transaction(function () use ($product): Product {
            $product->forceFill(['archived_at' => null])->save();
            $this->audit->record('product.restored', $product, after: ['name' => $product->name]);

            return $product;
        });
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function saveVariant(Product $product, ?ProductVariant $current, VariantData $data, int $index, bool $mayChangeCosts, string $baseCurrency, array &$counts): ProductVariant
    {
        $sku = $data->sku ?? $current->sku ?? $this->nextSku();

        $skuTaken = ProductVariant::query()
            ->whereRaw('upper(sku) = upper(?)', [$sku])
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current?->id))
            ->exists();

        if ($skuTaken) {
            throw ValidationException::withMessages(["variants.{$index}.sku" => __('Another product already uses this SKU.')]);
        }

        $variant = $current ?? new ProductVariant(['product_id' => $product->id]);
        $variant->fill(['name' => $data->name, 'sku' => $sku, 'position' => $index]);

        $oldCost = $current?->cost_minor;
        $newCost = $mayChangeCosts ? $data->cost?->getMinorAmount()->toInt() : $oldCost;

        if ($newCost !== $oldCost) {
            $variant->cost_minor = $newCost;
        }

        if ($current === null) {
            $counts['variants_added']++;
        } elseif ($variant->isDirty(['name', 'sku', 'position'])) {
            $counts['variants_changed']++;
        }

        $variant->save();

        if ($newCost !== $oldCost) {
            $this->history($variant, PriceChange::COST, null, $baseCurrency, $oldCost, $newCost);
            $counts['cost_changes']++;
        }

        $counts['price_changes'] += $this->syncPrices($variant, $current->prices ?? new Collection, $data->prices);

        return $variant;
    }

    /**
     * @param  Collection<int, VariantPrice>  $current
     * @param  array<string, array<string, Money>>  $wanted
     */
    private function syncPrices(ProductVariant $variant, Collection $current, array $wanted): int
    {
        $changes = 0;
        $byKey = $current->keyBy(fn (VariantPrice $price): string => $price->price_level_id.'|'.$price->currency);

        foreach ($wanted as $levelId => $prices) {
            foreach ($prices as $currency => $price) {
                $minor = $price->getMinorAmount()->toInt();
                $existing = $byKey->pull($levelId.'|'.$currency);

                if ($existing instanceof VariantPrice && $existing->price_minor === $minor) {
                    continue;
                }

                $old = $existing instanceof VariantPrice ? $existing->price_minor : null;

                if ($existing instanceof VariantPrice) {
                    $existing->forceFill(['price_minor' => $minor])->save();
                } else {
                    VariantPrice::query()->create([
                        'variant_id' => $variant->id,
                        'price_level_id' => $levelId,
                        'currency' => $currency,
                        'price_minor' => $minor,
                    ]);
                }

                $this->history($variant, PriceChange::PRICE, $levelId, $currency, $old, $minor);
                $changes++;
            }
        }

        // Prices cleared in the form.
        foreach ($byKey as $removed) {
            $removed->delete();
            $this->history($variant, PriceChange::PRICE, $removed->price_level_id, $removed->currency, $removed->price_minor, null);
            $changes++;
        }

        return $changes;
    }

    /**
     * @param  list<string>  $barcodes
     */
    private function syncBarcodes(ProductVariant $variant, array $barcodes, int $index): void
    {
        foreach ($barcodes as $position => $barcode) {
            $taken = VariantBarcode::query()->where('barcode', $barcode)->where('variant_id', '!=', $variant->id)->exists();

            if ($taken) {
                throw ValidationException::withMessages(["variants.{$index}.barcodes.{$position}" => __('Another product already has this barcode.')]);
            }
        }

        VariantBarcode::query()->where('variant_id', $variant->id)->whereNotIn('barcode', $barcodes)->delete();

        $have = VariantBarcode::query()->where('variant_id', $variant->id)->pluck('barcode')->all();

        foreach ($barcodes as $barcode) {
            if (! in_array($barcode, $have, true)) {
                VariantBarcode::query()->create(['variant_id' => $variant->id, 'barcode' => $barcode]);
            }
        }
    }

    private function history(ProductVariant $variant, string $kind, ?string $levelId, string $currency, ?int $old, ?int $new): void
    {
        PriceChange::query()->create([
            'variant_id' => $variant->id,
            'kind' => $kind,
            'price_level_id' => $levelId,
            'currency' => $currency,
            'old_minor' => $old,
            'new_minor' => $new,
            'changed_by_user_id' => $this->tenant->userId(),
        ]);
    }

    private function nextSku(): string
    {
        $highest = 0;

        foreach (ProductVariant::query()->where('sku', 'like', 'SKU-%')->pluck('sku') as $sku) {
            if (is_string($sku) && preg_match('/^SKU-(\d+)$/D', $sku, $m) === 1) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        return sprintf('SKU-%05d', $highest + 1);
    }
}
