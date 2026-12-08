<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Data\BulkEdit;
use App\Domain\Catalogue\Data\BulkEditResult;
use App\Domain\Catalogue\Data\BulkPriceChange;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Money\Margin;
use App\Domain\Money\Pricing;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PRD-14, PRD-10, LOC-01, ADR 0021: changes the category and one price of
 * many products at once, or works out what it would change.
 *
 * - Only typed prices change by a percentage or amount
 *   (`PriceAdjustment`); a variant or pack without one is skipped and
 *   counted, as is one the change would take to zero or below. An exact
 *   price is set on every chosen variant, added where there was none.
 * - For the business (no shop): the business prices change and shop prices
 *   are left alone, counted. For one shop: the change starts from the
 *   shop's own price, else the business price, and is saved as the shop's
 *   price; the business price is untouched.
 * - Every price change is a price history row, with the shop when it is a
 *   shop's price. One audit entry, and none when nothing changed.
 * - Runs with the business row locked, like the product form, so two saves
 *   never interleave.
 *
 * @phpstan-type Counts array{products: int, categories_changed: int, prices_changed: int, unchanged: int, no_price: int, would_be_free: int, shop_prices_kept: int, below_cost: int}
 */
final readonly class BulkEditProducts
{
    /** Rows shown in the preview. */
    private const int PREVIEW_ROWS = 100;

    public function __construct(
        private TenantContext $tenant,
        private Audit $audit,
        private TaxRates $taxRates,
    ) {}

    public function preview(BulkEdit $edit, bool $seesCosts): BulkEditResult
    {
        return $this->run($edit, false, $seesCosts);
    }

    public function apply(BulkEdit $edit): BulkEditResult
    {
        return DB::transaction(function () use ($edit): BulkEditResult {
            $result = $this->run($edit, true, false);

            if ($result->changedAnything()) {
                $this->audit->record('product.bulk_updated', after: $this->auditDetails($edit, $result));
            }

            return $result;
        });
    }

    private function run(BulkEdit $edit, bool $write, bool $seesCosts): BulkEditResult
    {
        $business = Business::query()->whereKey($this->tenant->requireBusinessId())
            ->when($write, fn ($query) => $query->lockForUpdate())
            ->firstOrFail();

        $products = Product::query()
            ->whereIn('id', $edit->productIds)
            ->whereNull('archived_at')
            ->with(['variants.prices', 'variants.shopPrices', 'variants.packs.prices', 'variants.packs.shopPrices'])
            ->orderBy('name')
            ->get();

        $counts = [
            'products' => $products->count(), 'categories_changed' => 0, 'prices_changed' => 0, 'unchanged' => 0,
            'no_price' => 0, 'would_be_free' => 0, 'shop_prices_kept' => 0, 'below_cost' => 0,
        ];
        $rows = [];
        $recategorised = [];

        if ($edit->changeCategory) {
            foreach ($products as $product) {
                if ($product->category_id !== $edit->categoryId) {
                    $counts['categories_changed']++;
                    $recategorised[] = $product->id;

                    if ($write) {
                        $product->forceFill(['category_id' => $edit->categoryId])->save();
                    }
                }
            }
        }

        if ($edit->price !== null) {
            $checksCost = $seesCosts
                && $edit->price->currency === $business->base_currency
                && PriceLevel::query()->whereKey($edit->price->levelId)->first()?->isRetail() === true;

            foreach ($products as $product) {
                $taxRate = $checksCost && $business->vat_registered ? $this->taxRates->today($product->tax_category) : '0';

                foreach ($product->variants as $variant) {
                    $targets = [[null, $variant->prices, $variant->shopPrices]];

                    if ($edit->price->packs && $edit->price->exact === null) {
                        foreach ($variant->packs as $pack) {
                            $targets[] = [$pack, $pack->prices, $pack->shopPrices];
                        }
                    }

                    foreach ($targets as [$pack, $prices, $shopPrices]) {
                        $row = $this->changePrice($edit->price, $product, $variant, $pack, $prices, $shopPrices, $write, $counts);

                        if ($row === null) {
                            continue;
                        }

                        $belowCost = $checksCost && $variant->cost_minor !== null && Margin::of(
                            $row['price'],
                            $this->cost($variant, $pack, $business->base_currency),
                            $taxRate,
                            $business->prices_include_tax,
                        )->isBelowCost();
                        $counts['below_cost'] += $belowCost ? 1 : 0;

                        if (count($rows) < self::PREVIEW_ROWS) {
                            $rows[] = [
                                'product' => $product->name,
                                'variant' => $variant->name,
                                'pack' => $pack?->name,
                                'old' => $row['old'] === null ? null : (string) $row['old']->getAmount(),
                                'new' => (string) $row['price']->getAmount(),
                                'below_cost' => $belowCost,
                            ];
                        }
                    }
                }
            }
        }

        return new BulkEditResult($counts, $rows, $recategorised);
    }

    /**
     * Changes one single's or pack's price, or counts why not.
     *
     * @param  Collection<int, VariantPrice>  $prices  Its business prices.
     * @param  Collection<int, VariantPrice>  $shopPrices  Its shop prices.
     * @param  Counts  $counts
     * @return array{old: Money|null, price: Money}|null The price it was and the new one; null when not changed.
     */
    private function changePrice(BulkPriceChange $change, Product $product, ProductVariant $variant, ?VariantPack $pack, Collection $prices, Collection $shopPrices, bool $write, array &$counts): ?array
    {
        $matches = fn (VariantPrice $price): bool => $price->price_level_id === $change->levelId && $price->currency === $change->currency;
        $businessPrice = $prices->first($matches);

        if ($change->shopId === null) {
            $counts['shop_prices_kept'] += $shopPrices->filter($matches)->count();
            $stored = $businessPrice;
        } else {
            $stored = $shopPrices->first(fn (VariantPrice $price): bool => $price->store_id === $change->shopId && $matches($price));
        }

        // What the price is now, where this change is made.
        $current = ($stored ?? $businessPrice)?->price();

        if ($change->exact !== null) {
            $new = $change->exact;
        } elseif ($current === null || $change->adjustment === null || $change->step === null) {
            $counts['no_price']++;

            return null;
        } else {
            $new = $change->adjustment->applyTo($current, $change->step);

            if ($new === null) {
                $counts['would_be_free']++;

                return null;
            }
        }

        if ($current !== null && $current->isEqualTo($new)) {
            $counts['unchanged']++;

            return null;
        }

        $counts['prices_changed']++;

        if ($write) {
            $minor = $new->getMinorAmount()->toInt();
            $oldMinor = $stored?->price_minor;

            if ($stored !== null) {
                $stored->forceFill(['price_minor' => $minor])->save();
            } else {
                VariantPrice::query()->create([
                    'variant_id' => $variant->id,
                    'pack_id' => $pack?->id,
                    'price_level_id' => $change->levelId,
                    'currency' => $change->currency,
                    'price_minor' => $minor,
                    'store_id' => $change->shopId,
                ]);
            }

            PriceChange::query()->create([
                'variant_id' => $variant->id,
                'pack_id' => $pack?->id,
                'kind' => PriceChange::PRICE,
                'price_level_id' => $change->levelId,
                'currency' => $change->currency,
                'old_minor' => $oldMinor,
                'new_minor' => $minor,
                'changed_by_user_id' => $this->tenant->userId(),
                'store_id' => $change->shopId,
            ]);
        }

        return ['old' => $current, 'price' => $new];
    }

    /**
     * The cost of one single or pack, in the base currency (ADR 0020).
     */
    private function cost(ProductVariant $variant, ?VariantPack $pack, string $baseCurrency): Money
    {
        $cost = Money::ofMinor($variant->cost_minor ?? 0, $baseCurrency);

        return $pack === null ? $cost : Pricing::forPack($cost, $pack->factor);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditDetails(BulkEdit $edit, BulkEditResult $result): array
    {
        $price = $edit->price;

        return [
            'products' => $result->counts['products'],
            'recategorised_ids' => $result->recategorised,
            'category' => $edit->changeCategory && $edit->categoryId !== null
                ? Category::query()->whereKey($edit->categoryId)->value('name')
                : null,
            'category_cleared' => $edit->changeCategory && $edit->categoryId === null,
            'categories_changed' => $result->counts['categories_changed'],
            'level' => $price === null ? null : PriceLevel::query()->whereKey($price->levelId)->value('name'),
            'currency' => $price?->currency,
            'shop' => $price?->shopId === null ? null : Store::query()->whereKey($price->shopId)->value('code'),
            'mode' => $price?->mode,
            'direction' => $price?->direction,
            'value' => $price?->value,
            'step' => $price?->step === null ? null : (string) $price->step->step->getAmount(),
            'rounding' => $price?->step?->direction->value,
            'packs' => $price !== null && $price->packs,
            'prices_changed' => $result->counts['prices_changed'],
            'no_price' => $result->counts['no_price'],
            'would_be_free' => $result->counts['would_be_free'],
            'shop_prices_kept' => $result->counts['shop_prices_kept'],
        ];
    }
}
