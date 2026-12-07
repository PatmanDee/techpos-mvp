<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\SaveProduct;
use App\Domain\Catalogue\DerivedPrices;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Currency\CurrentRates;
use App\Domain\Money\Margin;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Business;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\ProductRequest;
use App\Models\User;
use App\Policies\CataloguePolicy;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRD-01, PRD-02, PRD-09, PRD-10, ADR 0017: the products list and the
 * product form. Costs and margins are shown only to people who may see
 * cost prices; a price below cost is flagged, never refused.
 */
class ProductController extends Controller
{
    public function index(Request $request, TaxRates $taxRates): Response
    {
        Gate::authorize('viewAny', Product::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $retail = PriceLevel::query()->where('key', PriceLevel::RETAIL)->first();
        $q = trim($request->string('q')->value());
        $categoryId = $request->string('category_id')->value();

        $products = Product::query()
            ->with(['category', 'variants.prices', 'variants.barcodes'])
            ->when($request->boolean('archived'), fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->whereNull('archived_at'))
            ->when($categoryId !== '', fn ($query) => $query->where('category_id', $categoryId))
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'ilike', '%'.$q.'%')
                ->orWhereHas('variants', fn ($variant) => $variant
                    ->where('sku', 'ilike', $q.'%')
                    ->orWhereHas('barcodes', fn ($barcode) => $barcode->where('barcode', $q)))))
            ->orderBy('name')
            ->limit(500)
            ->get();

        return Inertia::render('business/products/index', [
            'products' => array_values($products->map(fn (Product $product): array => $this->row($product, $business, $retail, $seesCosts, $taxRates))->all()),
            'categories' => $this->categories(),
            'filters' => [
                'q' => $q,
                'category_id' => $categoryId === '' ? null : $categoryId,
                'archived' => $request->boolean('archived'),
            ],
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $business->base_currency,
        ]);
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
     * @return array<string, mixed>
     */
    private function row(Product $product, Business $business, ?PriceLevel $retail, bool $seesCosts, TaxRates $taxRates): array
    {
        $first = $product->variants->first();
        $price = $first === null ? null : $this->retailPrice($first, $retail, $business->base_currency);
        $margin = null;
        $belowCost = false;

        if ($seesCosts) {
            $rate = $business->vat_registered ? $taxRates->today($product->tax_category) : '0';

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
            }
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'category' => $product->category?->name,
            'variants' => $product->variants->count(),
            'sku' => $first?->sku,
            'barcode' => $first?->barcodes->first()?->barcode,
            'price' => $price === null ? null : (string) $price->getAmount(),
            'cost' => $seesCosts && $first?->cost_minor !== null ? (string) Money::ofMinor($first->cost_minor, $business->base_currency)->getAmount() : null,
            'margin' => $margin,
            'below_cost' => $belowCost,
            'available_for_sale' => $product->available_for_sale,
            'archived' => $product->archived_at !== null,
        ];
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
        $product?->load(['variants.prices', 'variants.barcodes']);
        $levels = PriceLevel::query()->whereNull('archived_at')->orderBy('position')->get();
        $derived = new DerivedPrices($business, app(CurrentRates::class));

        return Inertia::render('business/products/form', [
            'product' => $product === null ? null : [
                'id' => $product->id,
                'name' => $product->name,
                'category_id' => $product->category_id,
                'description' => $product->description,
                'tax_category' => $product->tax_category->value,
                'available_for_sale' => $product->available_for_sale,
                'archived' => $product->archived_at !== null,
                'variants' => array_values($product->variants->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'barcodes' => array_values($variant->barcodes->pluck('barcode')->all()),
                    'cost' => $seesCosts && $variant->cost_minor !== null ? (string) Money::ofMinor($variant->cost_minor, $business->base_currency)->getAmount() : null,
                    'prices' => $this->prices($variant),
                    'derived' => $derived->forVariant($variant, $levels),
                    'margin' => $seesCosts ? $this->margin($product, $variant, $business) : null,
                ])->all()),
            ],
            'categories' => $this->categories(),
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
            'history' => $product === null ? [] : $this->history($product, $seesCosts),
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
     * PRD-10: the latest price changes of the product's variants, newest
     * first. Cost changes only for people who may see costs.
     *
     * @return list<array<string, string|null>>
     */
    private function history(Product $product, bool $seesCosts): array
    {
        $variants = ProductVariant::query()->where('product_id', $product->id)->get()->keyBy('id');
        $changes = PriceChange::query()
            ->whereIn('variant_id', $variants->keys())
            ->when(! $seesCosts, fn ($query) => $query->where('kind', PriceChange::PRICE))
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();
        $levels = PriceLevel::query()->pluck('name', 'id');
        $people = User::query()->whereIn('id', $changes->pluck('changed_by_user_id')->filter()->unique()->values())->pluck('name', 'id');

        $amount = fn (?int $minor, string $currency): ?string => $minor === null ? null : (string) Money::ofMinor($minor, $currency)->getAmount();

        return array_values($changes->map(fn (PriceChange $change): array => [
            'kind' => $change->kind,
            'variant' => $variants->get($change->variant_id)?->name,
            'level' => $change->price_level_id === null ? null : self::text($levels->get($change->price_level_id)),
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
