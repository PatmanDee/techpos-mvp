<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\ManageCategories;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\Product;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\CatalogueNameRequest;
use App\Support\Http\Pagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PRD-01, ADR 0017: product categories. A category added from the product
 * form ("Add a category", ADR 0024) goes back to that form.
 */
class CategoryController extends Controller
{
    public const int PER_PAGE = 25;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Category::class);

        $counts = Product::query()->whereNull('archived_at')->whereNotNull('category_id')->get(['category_id'])
            ->countBy(fn (Product $product): string => (string) $product->category_id);

        $page = Pagination::query(Category::query()
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->orderBy('id'), Pagination::perPage($request, self::PER_PAGE));

        return Inertia::render('business/categories', [
            'pagination' => Pagination::props($page),
            'categories' => array_values($page->getCollection()
                ->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'products' => $counts->get($category->id, 0),
                    'archived' => $category->archived_at !== null,
                ])->all()),
        ]);
    }

    public function store(CatalogueNameRequest $request, ManageCategories $categories): RedirectResponse
    {
        $categories->create($request->name());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category added.')]);

        return $this->productForm($request) ?? to_route('business.categories.index');
    }

    public function update(CatalogueNameRequest $request, Category $category, ManageCategories $categories): RedirectResponse
    {
        $categories->rename($category, $request->name());

        return $this->done(__('Category saved.'));
    }

    public function archive(Category $category, ManageCategories $categories): RedirectResponse
    {
        Gate::authorize('archive', Category::class);

        $categories->archive($category);

        return $this->done(__('Category archived.'));
    }

    /**
     * Back to the product form named by `for_product`: "new", or the id of
     * one of the business's products. Null for anything else.
     */
    private function productForm(Request $request): ?RedirectResponse
    {
        $for = $request->string('for_product')->value();

        if ($for === 'new') {
            return to_route('business.products.create');
        }

        $product = Str::isUuid($for) ? Product::query()->find($for) : null;

        return $product === null ? null : to_route('business.products.edit', $product);
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.categories.index');
    }
}
