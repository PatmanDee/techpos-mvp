<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Data\VariantData;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Catalogue\Shared\Actions\SuggestBarcodes;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * PRD-01 to PRD-04, PRD-06, PRD-09, PRD-10, PRD-15, ADR 0017, ADR 0020: adds
 * or changes a product with its tile, variants, units, SKUs, barcodes, cost,
 * prices and packs, in one transaction.
 *
 * - SKUs are unique in the business whatever the case; an empty one gets
 *   the next SKU-00001. Barcodes are unique in the business, whether on a
 *   single or a pack.
 * - Every price and cost change is a price history row with who made it,
 *   naming the pack when it is a pack's price and the shop when it is a
 *   shop's own price (LOC-01, ADR 0021). A cost is changed only by someone
 *   who may see costs. Prices of an archived shop are left as they are.
 * - A variant or pack left out is archived, never deleted, and its barcodes
 *   are freed.
 * - A business that is not VAT-registered keeps the standard category
 *   (TAX-01): it sees no tax settings.
 * - The tile shows the first image only when the product has one.
 * - One audit entry for the product, and none when nothing changed.
 * - Its manufacturers' barcodes are suggested to the shared catalogue
 *   (MIG-01, ADR 0023).
 */
final readonly class SaveProduct
{
    public function __construct(
        private TenantContext $tenant,
        private Audit $audit,
        private SuggestBarcodes $suggestions,
    ) {}

    public function handle(?Product $product, ProductData $data, bool $mayChangeCosts): Product
    {
        return DB::transaction(function () use ($product, $data, $mayChangeCosts): Product {
            $saved = $this->save($product, $data, $mayChangeCosts);

            if ($saved->created) {
                $this->audit->record('product.created', $saved->product, after: [
                    'name' => $saved->product->name,
                    'variants' => count($data->variants),
                    'packs' => array_sum(array_map(fn (VariantData $variant): int => count($variant->packs), $data->variants)),
                ]);
            } elseif ($saved->changed()) {
                $this->audit->record('product.updated', $saved->product, after: [
                    'fields' => $saved->changedFields,
                    ...$saved->counts,
                ]);
            }

            return $saved->product;
        });
    }

    /**
     * Saves without an audit entry, for a caller that writes its own (the
     * CSV import, ADR 0022), and says what changed. Runs inside the
     * caller's transaction: it opens none of its own, because thousands of
     * nested Laravel transactions in one import cost time that grows with
     * the square of their number.
     */
    public function save(?Product $product, ProductData $data, bool $mayChangeCosts): SavedProduct
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('SaveProduct::save runs inside a transaction.');
        }

        $businessId = $this->tenant->requireBusinessId();

        return (function () use ($product, $data, $mayChangeCosts, $businessId): SavedProduct {
            // Serialises SKU numbering and the uniqueness checks per business.
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            if ($data->tileImage && ($product === null || ! ProductImage::query()->where('product_id', $product->id)->exists())) {
                throw ValidationException::withMessages(['tile.image' => __('Add an image first, then the tile can show it.')]);
            }

            $creating = $product === null;
            $product ??= new Product;
            $product->fill([
                'category_id' => $data->categoryId,
                'name' => $data->name,
                'description' => $data->description,
                'tax_category' => $business->vat_registered ? $data->taxCategory : TaxCategory::Standard,
                'available_for_sale' => $data->availableForSale,
                'tile_colour' => $data->tileColour,
                'tile_shape' => $data->tileShape,
                'tile_image' => $data->tileImage,
            ]);
            $changedFields = $creating ? [] : array_keys($product->getDirty());
            $product->save();

            $existing = $creating
                ? new Collection
                : ProductVariant::query()->where('product_id', $product->id)->whereNull('archived_at')->with(['prices', 'shopPrices', 'packs.prices', 'packs.shopPrices'])->get()->keyBy('id');

            $counts = [
                'price_changes' => 0, 'shop_price_changes' => 0, 'cost_changes' => 0,
                'variants_added' => 0, 'variants_changed' => 0, 'variants_archived' => 0,
                'packs_added' => 0, 'packs_changed' => 0, 'packs_archived' => 0,
                'barcodes_changed' => 0,
            ];
            $kept = [];
            /** @var list<string> $shops */
            $shops = array_values(Store::query()->whereNull('archived_at')->pluck('id')->all());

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
                $saved = $this->saveVariant($product, $current, $variant, $index, $mayChangeCosts, $business->base_currency, $shops, $counts);
                $packIds = $this->savePacks($saved, $current, $variant, $index, $shops, $counts);
                $counts['barcodes_changed'] += $this->syncBarcodes($saved, $variant, $packIds, $index);
            }

            $this->suggestions->handle($business, $data);

            return new SavedProduct($product, $creating, $changedFields, $counts);
        })();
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
     * @param  list<string>  $shops  The active shops' ids.
     * @param  array<string, int>  $counts
     */
    private function saveVariant(Product $product, ?ProductVariant $current, VariantData $data, int $index, bool $mayChangeCosts, string $baseCurrency, array $shops, array &$counts): ProductVariant
    {
        $sku = $data->sku ?? $current->sku ?? $this->nextSku();

        $skuTaken = ProductVariant::query()
            ->whereRaw('upper(sku) = upper(?)', [$sku])
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current?->id))
            ->exists();

        if ($skuTaken) {
            throw ValidationException::withMessages(["variants.{$index}.sku" => __('Another product already uses this SKU.')]);
        }

        // ADR 0020, ADR 0027: stock is kept in the unit, so once it has moved
        // the unit stays, or the stock would mean something else.
        if ($current !== null && $current->unit !== $data->unit && StockMovement::query()->where('variant_id', $current->id)->exists()) {
            throw ValidationException::withMessages(["variants.{$index}.unit" => __('This item has stock in :unit, so its unit stays :unit.', ['unit' => $current->unit->label()])]);
        }

        $variant = $current ?? new ProductVariant(['product_id' => $product->id]);
        $variant->fill([
            'name' => $data->name,
            'sku' => $sku,
            'unit' => $data->unit,
            'open_price' => $data->openPrice,
            'position' => $index,
        ]);

        if ($data->stock !== null) {
            $variant->fill(['track_stock' => $data->stock->track, 'low_stock_at' => $data->stock->lowStockAt]);
        }

        $oldCost = $current?->cost_minor;
        $newCost = $mayChangeCosts ? $data->cost?->getMinorAmount()->toInt() : $oldCost;

        if ($newCost !== $oldCost) {
            $variant->cost_minor = $newCost;
        }

        if ($current === null) {
            $counts['variants_added']++;
        } elseif ($variant->isDirty(['name', 'sku', 'unit', 'open_price', 'position', 'track_stock', 'low_stock_at'])) {
            $counts['variants_changed']++;
        }

        $variant->save();

        if ($newCost !== $oldCost) {
            $this->history($variant, null, PriceChange::COST, null, $baseCurrency, $oldCost, $newCost);
            $counts['cost_changes']++;
        }

        $counts['price_changes'] += $this->syncPrices($variant, null, null, $current->prices ?? new Collection, $data->prices);
        $counts['shop_price_changes'] += $this->syncShopPrices($variant, null, $shops, $current->shopPrices ?? new Collection, $data->shopPrices);

        return $variant;
    }

    /**
     * Saves the packs the form lists, archives the others, and returns the
     * saved packs' ids in the form's order.
     *
     * @param  list<string>  $shops  The active shops' ids.
     * @param  array<string, int>  $counts
     * @return list<string>
     */
    private function savePacks(ProductVariant $variant, ?ProductVariant $current, VariantData $data, int $index, array $shops, array &$counts): array
    {
        $existing = ($current->packs ?? new Collection)->keyBy('id');
        $kept = [];

        foreach ($data->packs as $position => $pack) {
            if ($pack->id !== null) {
                if (! $existing->has($pack->id)) {
                    throw ValidationException::withMessages(["variants.{$index}.packs.{$position}.id" => __('This pack does not belong to this variant.')]);
                }

                $kept[] = $pack->id;
            }
        }

        foreach ($existing as $id => $old) {
            if (! in_array($id, $kept, true)) {
                VariantBarcode::query()->where('pack_id', $old->id)->delete();
                $old->forceFill(['archived_at' => now()])->save();
                $counts['packs_archived']++;
            }
        }

        $ids = [];

        foreach ($data->packs as $position => $pack) {
            $old = $pack->id === null ? null : $existing->get($pack->id);
            $saved = $old ?? new VariantPack(['variant_id' => $variant->id]);
            $saved->fill([
                'name' => $pack->name,
                'factor' => (string) BigDecimal::of($pack->factor)->toScale(3),
                'sold' => $pack->sold,
                'bought' => $pack->bought,
                'position' => $position,
            ]);

            if ($old === null) {
                $counts['packs_added']++;
            } elseif ($saved->isDirty(['name', 'factor', 'sold', 'bought', 'position'])) {
                $counts['packs_changed']++;
            }

            $saved->save();
            $changes = $this->syncPrices($variant, $saved->id, null, $old->prices ?? new Collection, $pack->prices);
            $counts['price_changes'] += $changes;
            $shopChanges = $this->syncShopPrices($variant, $saved->id, $shops, $old->shopPrices ?? new Collection, $pack->shopPrices);
            $counts['shop_price_changes'] += $shopChanges;
            $changes += $shopChanges;

            if ($old !== null && $changes > 0 && ! $saved->wasChanged()) {
                $counts['packs_changed']++;
            }

            $ids[] = $saved->id;
        }

        return $ids;
    }

    /**
     * LOC-01: each active shop's own prices, synced as any price. A shop
     * left out of the form has none; an archived shop's are kept.
     *
     * @param  list<string>  $shops  The active shops' ids.
     * @param  Collection<int, VariantPrice>  $current
     * @param  array<string, array<string, array<string, Money>>>  $wanted  By shop id, then level id, then ISO code.
     */
    private function syncShopPrices(ProductVariant $variant, ?string $packId, array $shops, Collection $current, array $wanted): int
    {
        $changes = 0;

        foreach ($shops as $shopId) {
            $changes += $this->syncPrices(
                $variant,
                $packId,
                $shopId,
                $current->filter(fn (VariantPrice $price): bool => $price->store_id === $shopId)->values(),
                $wanted[$shopId] ?? [],
            );
        }

        return $changes;
    }

    /**
     * @param  Collection<int, VariantPrice>  $current
     * @param  array<string, array<string, Money>>  $wanted
     */
    private function syncPrices(ProductVariant $variant, ?string $packId, ?string $shopId, Collection $current, array $wanted): int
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
                        'pack_id' => $packId,
                        'price_level_id' => $levelId,
                        'currency' => $currency,
                        'price_minor' => $minor,
                        'store_id' => $shopId,
                    ]);
                }

                $this->history($variant, $packId, PriceChange::PRICE, $levelId, $currency, $old, $minor, $shopId);
                $changes++;
            }
        }

        // Prices cleared in the form.
        foreach ($byKey as $removed) {
            $removed->delete();
            $this->history($variant, $packId, PriceChange::PRICE, $removed->price_level_id, $removed->currency, $removed->price_minor, null, $shopId);
            $changes++;
        }

        return $changes;
    }

    /**
     * The barcodes of the single and of each pack, unique in the business:
     * a barcode may move between the single and a pack of the same variant.
     *
     * @param  list<string>  $packIds  The saved packs' ids, in the form's order.
     * @return int The barcodes added, moved or removed.
     */
    private function syncBarcodes(ProductVariant $variant, VariantData $data, array $packIds, int $index): int
    {
        $changes = 0;
        /** @var array<string, array{pack: string|null, field: string}> $wanted */
        $wanted = [];
        $add = function (string $barcode, ?string $packId, string $field) use (&$wanted): void {
            if (isset($wanted[$barcode])) {
                throw ValidationException::withMessages([$field => __('This barcode is listed twice.')]);
            }

            $wanted[$barcode] = ['pack' => $packId, 'field' => $field];
        };

        foreach ($data->barcodes as $position => $barcode) {
            $add($barcode, null, "variants.{$index}.barcodes.{$position}");
        }

        foreach ($data->packs as $packIndex => $pack) {
            foreach ($pack->barcodes as $position => $barcode) {
                $add($barcode, $packIds[$packIndex], "variants.{$index}.packs.{$packIndex}.barcodes.{$position}");
            }
        }

        foreach ($wanted as $barcode => $target) {
            $taken = VariantBarcode::query()->where('barcode', $barcode)->where('variant_id', '!=', $variant->id)->exists();

            if ($taken) {
                throw ValidationException::withMessages([$target['field'] => __('Another product already has this barcode.')]);
            }
        }

        $have = VariantBarcode::query()->where('variant_id', $variant->id)->get()->keyBy('barcode');

        foreach ($have as $barcode => $row) {
            if (! isset($wanted[(string) $barcode])) {
                $row->delete();
                $changes++;
            } elseif ($row->pack_id !== $wanted[(string) $barcode]['pack']) {
                $row->forceFill(['pack_id' => $wanted[(string) $barcode]['pack']])->save();
                $changes++;
            }
        }

        foreach ($wanted as $barcode => $target) {
            if (! $have->has($barcode)) {
                VariantBarcode::query()->create(['variant_id' => $variant->id, 'pack_id' => $target['pack'], 'barcode' => (string) $barcode]);
                $changes++;
            }
        }

        return $changes;
    }

    private function history(ProductVariant $variant, ?string $packId, string $kind, ?string $levelId, string $currency, ?int $old, ?int $new, ?string $shopId = null): void
    {
        PriceChange::query()->create([
            'variant_id' => $variant->id,
            'pack_id' => $packId,
            'kind' => $kind,
            'price_level_id' => $levelId,
            'currency' => $currency,
            'old_minor' => $old,
            'new_minor' => $new,
            'changed_by_user_id' => $this->tenant->userId(),
            'store_id' => $shopId,
        ]);
    }

    private function nextSku(): string
    {
        // Worked out in the database: an import adds thousands of SKUs in one go (ADR 0022).
        $highest = ProductVariant::query()
            ->whereRaw("sku ~ '^SKU-[0-9]{1,18}$'")
            ->max(DB::raw('substring(sku from 5)::bigint'));

        return sprintf('SKU-%05d', (is_numeric($highest) ? (int) $highest : 0) + 1);
    }
}
