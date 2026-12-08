<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\ManagePriceLevels;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\CatalogueNameRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRD-09, ADR 0017: Retail, Wholesale and custom price levels. Each shows
 * how many active products have a business-wide price on it (ADR 0024).
 */
class PriceLevelController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', PriceLevel::class);

        $priced = $this->pricedProducts();

        return Inertia::render('business/price-levels', [
            'products' => Product::query()->whereNull('archived_at')->count(),
            'levels' => array_values(PriceLevel::query()
                ->orderByRaw('archived_at is not null')
                ->orderBy('position')
                ->get()
                ->map(fn (PriceLevel $level): array => [
                    'id' => $level->id,
                    'key' => $level->key,
                    'name' => $level->name,
                    'archived' => $level->archived_at !== null,
                    'products' => $priced[$level->id] ?? 0,
                ])->all()),
        ]);
    }

    /**
     * Active products with a business-wide price (a variant's or a pack's,
     * not a shop's own) on each level, by level id. One query; the variant
     * prices are scoped to the business, so the joined rows are too.
     *
     * @return array<string, int>
     */
    private function pricedProducts(): array
    {
        $counts = [];

        $rows = VariantPrice::query()->toBase()
            ->join('product_variants', 'product_variants.id', '=', 'variant_prices.variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('variant_prices.store_id')
            ->whereNull('product_variants.archived_at')
            ->whereNull('products.archived_at')
            ->groupBy('variant_prices.price_level_id')
            ->selectRaw('variant_prices.price_level_id as level, count(distinct products.id) as products')
            ->get();

        foreach ($rows as $row) {
            if (is_string($row->level ?? null) && is_numeric($row->products ?? null)) {
                $counts[$row->level] = (int) $row->products;
            }
        }

        return $counts;
    }

    public function store(CatalogueNameRequest $request, ManagePriceLevels $levels): RedirectResponse
    {
        $levels->create($request->name());

        return $this->done(__('Price level added.'));
    }

    public function update(CatalogueNameRequest $request, PriceLevel $priceLevel, ManagePriceLevels $levels): RedirectResponse
    {
        $levels->rename($priceLevel, $request->name());

        return $this->done(__('Price level saved.'));
    }

    public function archive(PriceLevel $priceLevel, ManagePriceLevels $levels): RedirectResponse
    {
        Gate::authorize('archive', PriceLevel::class);

        $levels->archive($priceLevel);

        return $this->done(__('Price level archived.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.price-levels.index');
    }
}
