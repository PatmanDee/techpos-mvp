<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\BulkEditProducts;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Catalogue\ProductSearch;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\BulkEditRequest;
use App\Models\User;
use App\Policies\CataloguePolicy;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRD-14, LOC-01, ADR 0021: bulk edit of prices and categories. The page
 * shows what was chosen on the products list and the form; a preview comes
 * back as flash data and changes nothing; applying goes back to the list.
 */
class ProductBulkController extends Controller
{
    /** Rounding steps offered, in minor units of the chosen currency. */
    private const array STEPS = [1, 5, 10, 50, 100, 500, 1000];

    public function show(Request $request): Response
    {
        Gate::authorize('update', Product::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $all = $request->boolean('all');
        $q = trim($request->string('q')->value());
        $categoryId = $request->string('category_id')->value();
        $ids = array_values(array_filter((array) $request->query('ids', []), fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));
        $chosen = $all
            ? ProductSearch::query($q, $categoryId === '' ? null : $categoryId, false)
            : Product::query()->whereIn('id', $ids)->whereNull('archived_at')->orderBy('name');
        $currencies = PricedCurrencies::of($business);
        $shops = Store::query()->whereNull('archived_at')->orderBy('name')->get();
        $user = $request->user();

        return Inertia::render('business/products/bulk', [
            'selection' => [
                'all' => $all,
                'ids' => $all ? [] : $ids,
                'q' => $q,
                'category_id' => $categoryId === '' ? null : $categoryId,
                'count' => (clone $chosen)->count(),
                'names' => array_values(array_filter((clone $chosen)->limit(10)->pluck('name')->all(), 'is_string')),
            ],
            'categories' => array_values(Category::query()->whereNull('archived_at')->orderBy('name')->get()
                ->map(fn (Category $category): array => ['id' => $category->id, 'name' => $category->name])->all()),
            'priceLevels' => array_values(PriceLevel::query()->whereNull('archived_at')->orderBy('position')->get()
                ->map(fn (PriceLevel $level): array => ['id' => $level->id, 'key' => $level->key, 'name' => $level->name])->all()),
            'currencies' => $currencies,
            'baseCurrency' => $business->base_currency,
            'shops' => $shops->count() < 2 ? [] : array_values($shops
                ->map(fn (Store $shop): array => ['id' => $shop->id, 'name' => $shop->name, 'code' => $shop->code])->all()),
            'steps' => array_combine($currencies, array_map(self::steps(...), $currencies)),
            'defaultSteps' => $this->defaultSteps($currencies),
            'canSeeCosts' => $user instanceof User && CataloguePolicy::seesCosts($user),
            'maxVariants' => BulkEditRequest::MAX_VARIANTS,
        ]);
    }

    public function preview(BulkEditRequest $request, BulkEditProducts $bulk): RedirectResponse
    {
        Inertia::flash('bulk_preview', $bulk->preview($request->toData(), $request->seesCosts())->toArray());

        return back();
    }

    public function update(BulkEditRequest $request, BulkEditProducts $bulk): RedirectResponse
    {
        $result = $bulk->apply($request->toData());

        Inertia::flash('toast', ['type' => 'success', 'message' => $result->changedAnything()
            ? __('Bulk edit saved: :prices prices and :categories categories changed.', [
                'prices' => $result->counts['prices_changed'],
                'categories' => $result->counts['categories_changed'],
            ])
            : __('Nothing needed changing.')]);

        return to_route('business.products.index');
    }

    /**
     * @return list<string>
     */
    private static function steps(string $currency): array
    {
        return array_map(fn (int $minor): string => (string) Money::ofMinor($minor, $currency)->getAmount(), self::STEPS);
    }

    /**
     * The step each currency's prices round to on the Currencies page
     * (CUR-05), else one minor unit, to the nearest.
     *
     * @param  list<string>  $currencies
     * @return array<string, array{step: string, rounding: string}>
     */
    private function defaultSteps(array $currencies): array
    {
        $defaults = [];
        $configured = BusinessCurrency::query()->whereNull('archived_at')->get()->keyBy('currency');

        foreach ($currencies as $currency) {
            $step = $configured->get($currency)?->priceStep();
            $defaults[$currency] = [
                'step' => (string) ($step->step ?? Money::ofMinor(1, $currency))->getAmount(),
                'rounding' => $step->direction->value ?? 'nearest',
            ];
        }

        return $defaults;
    }
}
