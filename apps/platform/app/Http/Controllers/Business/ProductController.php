<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\SaveProduct;
use App\Domain\Catalogue\DerivedPrices;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Catalogue\ProductSearch;
use App\Domain\Catalogue\Tile;
use App\Domain\Catalogue\Unit;
use App\Domain\Currency\CurrentRates;
use App\Domain\Money\Margin;
use App\Domain\Money\Pricing;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Stock\Quantity;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\ProductRequest;
use App\Models\User;
use App\Policies\CataloguePolicy;
use App\Support\Http\Pagination;
use App\Support\Http\Sorting;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRD-01, PRD-02, PRD-09, PRD-10, ADR 0017: the products list and the
 * product form. Costs and margins are shown only to people who may see
 * cost prices; a price below cost is flagged, never refused. The list has
 * pages of 50 (ADR 0021), sorts on the server and shows the business's
 * figures above the table (ADR 0024).
 */
class ProductController extends Controller
{
    private const int PER_PAGE = 50;

    public function index(Request $request, TaxRates $taxRates): Response
    {
        Gate::authorize('viewAny', Product::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $retail = PriceLevel::query()->where('key', PriceLevel::RETAIL)->first();
        $levels = PriceLevel::query()->whereNull('archived_at')->orderBy('position')->get();
        $derived = new DerivedPrices($business, app(CurrentRates::class));
        $q = trim($request->string('q')->value());
        $categoryId = $request->string('category_id')->value();

        $sorting = Sorting::from($request, ProductSearch::SORTS, 'name');

        $products = Pagination::query(ProductSearch::sorted(ProductSearch::query($q, $categoryId, $request->boolean('archived')), $sorting->key, $sorting->descending)
            ->with(['category', 'variants.prices', 'variants.barcodes', 'variants.packs.prices', 'images']), Pagination::perPage($request, self::PER_PAGE));

        $props = [
            'products' => array_values(array_map(fn (Product $product): array => $this->row($product, $business, $retail, $seesCosts, $taxRates, $derived, $levels), $products->items())),
            'pagination' => Pagination::props($products),
            'sort' => $sorting->props(),
            'summary' => ProductSearch::counts(),
            'categories' => $this->categories(),
            'filters' => [
                'q' => $q,
                'category_id' => $categoryId === '' ? null : $categoryId,
                'archived' => $request->boolean('archived'),
            ],
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $business->base_currency,
        ];

        if ($seesCosts) {
            // Every active product's margins: loaded after the page shows.
            $props['belowCost'] = Inertia::defer(fn (): int => $this->belowCostCount($business, $retail, $taxRates, $derived, $levels));
        }

        return Inertia::render('business/products/index', $props);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Product::class);

        return $this->form($request, null);
    }

    public function store(ProductRequest $request, SaveProduct $save): RedirectResponse
    {
        $product = $save->handle(null, $request->toData(), $request->mayChangeCosts());

        return $this->done(__(':name added.', ['name' => $product->name]));
    }

    public function edit(Request $request, Product $product): Response
    {
        Gate::authorize('update', Product::class);

        return $this->form($request, $product);
    }

    public function update(ProductRequest $request, Product $product, SaveProduct $save): RedirectResponse
    {
        $save->handle($product, $request->toData(), $request->mayChangeCosts());

        return $this->done(__(':name saved.', ['name' => $product->name]));
    }

    public function archive(Product $product, SaveProduct $save): RedirectResponse
    {
        Gate::authorize('archive', Product::class);

        $save->archive($product);

        return $this->done(__(':name archived.', ['name' => $product->name]));
    }

    public function restore(Product $product, SaveProduct $save): RedirectResponse
    {
        Gate::authorize('restore', Product::class);

        $save->restore($product);

        return $this->done(__(':name restored.', ['name' => $product->name]));
    }

    /**
     * @param  Collection<int, PriceLevel>  $levels
     * @return array<string, mixed>
     */
    private function row(Product $product, Business $business, ?PriceLevel $retail, bool $seesCosts, TaxRates $taxRates, DerivedPrices $derived, Collection $levels): array
    {
        $first = $product->variants->first();
        $price = $first === null ? null : $this->retailPrice($first, $retail, $business->base_currency);
        ['margin' => $margin, 'below_cost' => $belowCost] = $seesCosts
            ? $this->margins($product, $business, $retail, $taxRates, $derived, $levels)
            : ['margin' => null, 'below_cost' => false];
        $image = $product->images->first();

        return [
            'id' => $product->id,
            'name' => $product->name,
            'category' => $product->category?->name,
            'variants' => $product->variants->count(),
            'packs' => $product->variants->sum(fn (ProductVariant $variant): int => $variant->packs->count()),
            'unit' => $first?->unit->value,
            'sku' => $first?->sku,
            'barcode' => $first?->barcodes->first()?->barcode,
            'price' => $price === null ? null : (string) $price->getAmount(),
            'cost' => $seesCosts && $first?->cost_minor !== null ? (string) Money::ofMinor($first->cost_minor, $business->base_currency)->getAmount() : null,
            'margin' => $margin,
            'below_cost' => $belowCost,
            'available_for_sale' => $product->available_for_sale,
            'archived' => $product->archived_at !== null,
            'thumb_url' => $image === null ? null : route('business.products.images.show', [$product, $image, 'thumb']),
        ];
    }

    /**
     * The first variant's Retail margin, and whether any variant or pack
     * sells below cost (ADR 0017, ADR 0020). Needs the variants' prices and
     * packs loaded.
     *
     * @param  Collection<int, PriceLevel>  $levels
     * @return array{margin: string|null, below_cost: bool}
     */
    private function margins(Product $product, Business $business, ?PriceLevel $retail, TaxRates $taxRates, DerivedPrices $derived, Collection $levels): array
    {
        $first = $product->variants->first();
        $rate = $business->vat_registered ? $taxRates->today($product->tax_category) : '0';
        $margin = null;
        $belowCost = false;

        foreach ($product->variants as $variant) {
            $variantPrice = $this->retailPrice($variant, $retail, $business->base_currency);

            if ($variantPrice === null || $variant->cost_minor === null) {
                continue;
            }

            $result = Margin::of($variantPrice, Money::ofMinor($variant->cost_minor, $business->base_currency), $rate, $business->prices_include_tax);
            $belowCost = $belowCost || $result->isBelowCost();

            if ($variant->is($first)) {
                $margin = $result->percent === null ? null : (string) $result->percent;
            }

            foreach ($variant->packs as $pack) {
                $belowCost = $belowCost || ($this->packMargin($variant, $pack, $business, $rate, $derived, $levels)['below_cost'] ?? false);
            }
        }

        return ['margin' => $margin, 'below_cost' => $belowCost];
    }

    /**
     * How many active products sell something below cost, for the summary
     * figures. Reads the catalogue in chunks.
     *
     * @param  Collection<int, PriceLevel>  $levels
     */
    private function belowCostCount(Business $business, ?PriceLevel $retail, TaxRates $taxRates, DerivedPrices $derived, Collection $levels): int
    {
        $count = 0;

        ProductSearch::query('', null, false)
            ->with(['variants.prices', 'variants.packs.prices'])
            ->chunk(200, function (Collection $products) use (&$count, $business, $retail, $taxRates, $derived, $levels): void {
                foreach ($products as $product) {
                    if ($this->margins($product, $business, $retail, $taxRates, $derived, $levels)['below_cost']) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    private function retailPrice(ProductVariant $variant, ?PriceLevel $retail, string $currency): ?Money
    {
        $price = $variant->prices->first(fn (VariantPrice $price): bool => $price->price_level_id === $retail?->id && $price->currency === $currency);

        return $price?->price();
    }

    private function form(Request $request, ?Product $product): Response
    {
        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $product?->load(['variants.prices', 'variants.shopPrices', 'variants.barcodes', 'variants.packs.prices', 'variants.packs.shopPrices', 'variants.packs.barcodes', 'images']);
        $levels = PriceLevel::query()->whereNull('archived_at')->orderBy('position')->get();
        $derived = new DerivedPrices($business, app(CurrentRates::class));
        // ADR 0027: variants whose stock has moved keep their unit.
        $moved = $product === null
            ? collect()
            : StockMovement::query()->whereIn('variant_id', $product->variants->pluck('id'))->distinct()->pluck('variant_id');

        return Inertia::render('business/products/form', [
            'product' => $product === null ? null : [
                'id' => $product->id,
                'name' => $product->name,
                'category_id' => $product->category_id,
                'description' => $product->description,
                'tax_category' => $product->tax_category->value,
                'available_for_sale' => $product->available_for_sale,
                'archived' => $product->archived_at !== null,
                'tile' => ['colour' => $product->tile_colour, 'shape' => $product->tile_shape, 'image' => $product->tile_image],
                'images' => array_values($product->images->map(fn (ProductImage $image): array => [
                    'id' => $image->id,
                    'url' => route('business.products.images.show', [$product, $image, 'full']),
                    'thumb_url' => route('business.products.images.show', [$product, $image, 'thumb']),
                    'width' => $image->width,
                    'height' => $image->height,
                ])->all()),
                'variants' => array_values($product->variants->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'barcodes' => array_values($variant->barcodes->pluck('barcode')->all()),
                    'cost' => $seesCosts && $variant->cost_minor !== null ? (string) Money::ofMinor($variant->cost_minor, $business->base_currency)->getAmount() : null,
                    'prices' => $this->prices($variant),
                    'shop_prices' => $this->shopPrices($variant->shopPrices),
                    'derived' => $derived->forVariant($variant, $levels),
                    'margin' => $seesCosts ? $this->margin($product, $variant, $business) : null,
                    'unit' => $variant->unit->value,
                    'open_price' => $variant->open_price,
                    'track_stock' => $variant->track_stock,
                    'low_stock_at' => $variant->low_stock_at === null ? null : Quantity::show($variant->low_stock_at),
                    'has_stock_movements' => $moved->contains($variant->id),
                    'packs' => array_values($variant->packs->map(fn (VariantPack $pack): array => [
                        'id' => $pack->id,
                        'name' => $pack->name,
                        'factor' => (string) BigDecimal::of($pack->factor)->strippedOfTrailingZeros(),
                        'sold' => $pack->sold,
                        'bought' => $pack->bought,
                        'barcodes' => array_values($pack->barcodes->pluck('barcode')->all()),
                        'prices' => $this->packPrices($pack),
                        'shop_prices' => $this->shopPrices($pack->shopPrices),
                        'worked_out' => $derived->forPack($variant, $pack, $levels),
                        'margin' => $seesCosts ? $this->packMargin($variant, $pack, $business, $this->taxRate($product, $business), $derived, $levels) : null,
                    ])->all()),
                ])->all()),
            ],
            'categories' => $this->categories(),
            'shops' => $this->shops(),
            'priceLevels' => array_values($levels
                ->map(fn (PriceLevel $level): array => ['id' => $level->id, 'key' => $level->key, 'name' => $level->name])->all()),
            'currencies' => PricedCurrencies::of($business),
            'baseCurrency' => $business->base_currency,
            'pricingMode' => $business->pricing_mode->value,
            'missingRates' => $derived->missingRates(),
            'pricesIncludeTax' => $business->prices_include_tax,
            'vatRegistered' => $business->vat_registered,
            'taxCategories' => array_map(fn (TaxCategory $category): array => ['value' => $category->value, 'label' => $category->label()], TaxCategory::cases()),
            'canSeeCosts' => $seesCosts,
            'units' => array_map(fn (Unit $unit): array => ['value' => $unit->value, 'label' => $unit->label(), 'fractions' => $unit->allowsFractions()], Unit::cases()),
            'tileColours' => Tile::COLOURS,
            'history' => $product === null ? [] : $this->history($product, $seesCosts),
            'keepsStock' => Gate::allows('viewAny', StockLevel::class),
        ]);
    }

    /**
     * The saved Retail price's margin (ADR 0017), worked out on the server
     * with the money kernel; null without a cost or a price.
     *
     * @return array{percent: string|null, profit: string, below_cost: bool}|null
     */
    private function margin(Product $product, ProductVariant $variant, Business $business): ?array
    {
        $retail = PriceLevel::query()->where('key', PriceLevel::RETAIL)->first();
        $price = $this->retailPrice($variant, $retail, $business->base_currency);

        if ($price === null || $variant->cost_minor === null) {
            return null;
        }

        $rate = $business->vat_registered ? app(TaxRates::class)->today($product->tax_category) : '0';
        $margin = Margin::of($price, Money::ofMinor($variant->cost_minor, $business->base_currency), $rate, $business->prices_include_tax);

        return [
            'percent' => $margin->percent === null ? null : (string) $margin->percent,
            'profit' => (string) $margin->profit->getAmount(),
            'below_cost' => $margin->isBelowCost(),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function prices(ProductVariant $variant): array
    {
        $prices = [];

        foreach ($variant->prices as $price) {
            $prices[$price->price_level_id][$price->currency] = (string) $price->price()->getAmount();
        }

        return $prices;
    }

    /**
     * LOC-01: a single's or pack's own shop prices, by shop id, level id
     * and currency, as decimal strings.
     *
     * @param  Collection<int, VariantPrice>  $prices
     * @return array<string, array<string, array<string, string>>>
     */
    private function shopPrices(Collection $prices): array
    {
        $byShop = [];

        foreach ($prices as $price) {
            if ($price->store_id !== null) {
                $byShop[$price->store_id][$price->price_level_id][$price->currency] = (string) $price->price()->getAmount();
            }
        }

        return $byShop;
    }

    /**
     * LOC-01, ADR 0021: shop prices are offered only with two or more
     * active shops.
     *
     * @return list<array{id: string, name: string, code: string}>
     */
    private function shops(): array
    {
        $shops = Store::query()->whereNull('archived_at')->orderBy('name')->get();

        if ($shops->count() < 2) {
            return [];
        }

        return array_values($shops->map(fn (Store $shop): array => ['id' => $shop->id, 'name' => $shop->name, 'code' => $shop->code])->all());
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function packPrices(VariantPack $pack): array
    {
        $prices = [];

        foreach ($pack->prices as $price) {
            $prices[$price->price_level_id][$price->currency] = (string) $price->price()->getAmount();
        }

        return $prices;
    }

    /**
     * A pack's margin (ADR 0020): its Retail price in the base currency,
     * typed or worked out, against the cost of its units. Null without a
     * cost or a price.
     *
     * @param  Collection<int, PriceLevel>  $levels
     * @return array{percent: string|null, profit: string, below_cost: bool}|null
     */
    private function packMargin(ProductVariant $variant, VariantPack $pack, Business $business, string|BigDecimal $rate, DerivedPrices $derived, Collection $levels): ?array
    {
        $price = $derived->packRetail($variant, $pack, $levels);

        if ($price === null || $variant->cost_minor === null) {
            return null;
        }

        $cost = Pricing::forPack(Money::ofMinor($variant->cost_minor, $business->base_currency), $pack->factor);
        $margin = Margin::of($price, $cost, $rate, $business->prices_include_tax);

        return [
            'percent' => $margin->percent === null ? null : (string) $margin->percent,
            'profit' => (string) $margin->profit->getAmount(),
            'below_cost' => $margin->isBelowCost(),
        ];
    }

    private function taxRate(Product $product, Business $business): string|BigDecimal
    {
        return $business->vat_registered ? app(TaxRates::class)->today($product->tax_category) : '0';
    }

    /**
     * PRD-10: the latest price changes of the product's variants, newest
     * first. Cost changes only for people who may see costs.
     *
     * @return list<array<string, string|null>>
     */
    private function history(Product $product, bool $seesCosts): array
    {
        $variants = ProductVariant::query()->where('product_id', $product->id)->get()->keyBy('id');
        $packs = VariantPack::query()->whereIn('variant_id', $variants->keys())->pluck('name', 'id');
        $changes = PriceChange::query()
            ->whereIn('variant_id', $variants->keys())
            ->when(! $seesCosts, fn ($query) => $query->where('kind', PriceChange::PRICE))
            ->orderByDesc('created_at')
            // Changes saved together share a time; ids (UUIDv7) keep the order they were made in.
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        $levels = PriceLevel::query()->pluck('name', 'id');
        $shops = Store::query()->pluck('name', 'id');
        $people = User::query()->whereIn('id', $changes->pluck('changed_by_user_id')->filter()->unique()->values())->pluck('name', 'id');

        $amount = fn (?int $minor, string $currency): ?string => $minor === null ? null : (string) Money::ofMinor($minor, $currency)->getAmount();

        return array_values($changes->map(fn (PriceChange $change): array => [
            'kind' => $change->kind,
            'variant' => $variants->get($change->variant_id)?->name,
            'pack' => $change->pack_id === null ? null : self::text($packs->get($change->pack_id)),
            'level' => $change->price_level_id === null ? null : self::text($levels->get($change->price_level_id)),
            'shop' => $change->store_id === null ? null : self::text($shops->get($change->store_id)),
            'currency' => $change->currency,
            'old' => $amount($change->old_minor, $change->currency),
            'new' => $amount($change->new_minor, $change->currency),
            'by' => $change->changed_by_user_id === null ? null : self::text($people->get($change->changed_by_user_id)),
            'at' => $change->created_at->toIso8601String(),
        ])->all());
    }

    /**
     * @return list<array{id: string, name: string, archived: bool}>
     */
    private function categories(): array
    {
        return array_values(Category::query()->orderBy('name')->get()
            ->map(fn (Category $category): array => ['id' => $category->id, 'name' => $category->name, 'archived' => $category->archived_at !== null])->all());
    }

    private function seesCosts(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && CataloguePolicy::seesCosts($user);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.products.index');
    }
}
