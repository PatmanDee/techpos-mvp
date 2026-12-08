<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PRD-01, ADR 0017, ADR 0021: the products list has pages of 50, in name
| order, with the search, category and archived filters kept from page to
| page. The total is shown, so a bulk edit can say how many products match.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * Adds products named "Item 001" onwards, each with one variant at USD 1.00.
 */
function listedProducts(int $count, ?Category $category = null, string $prefix = 'Item'): void
{
    inBusiness(test()->business, function () use ($count, $category, $prefix) {
        $retail = PriceLevel::query()->where('key', 'retail')->sole();

        for ($i = 1; $i <= $count; $i++) {
            $product = Product::query()->create(['name' => sprintf('%s %03d', $prefix, $i), 'category_id' => $category?->id, 'tax_category' => 'standard', 'available_for_sale' => true]);
            $variant = ProductVariant::query()->create(['product_id' => $product->id, 'sku' => sprintf('%s-%03d', strtoupper($prefix), $i), 'position' => 0]);
            VariantPrice::query()->create(['variant_id' => $variant->id, 'price_level_id' => $retail->id, 'currency' => 'USD', 'price_minor' => 100]);
        }
    });
}

it('shows 50 products a page, in name order, with the total', function () {
    listedProducts(55);

    $this->get(route('business.products.index'))->assertInertia(fn (Assert $page) => $page
        ->has('products', 50)
        ->where('products.0.name', 'Item 001')
        ->where('products.49.name', 'Item 050')
        ->where('pagination', ['page' => 1, 'last_page' => 2, 'per_page' => 50, 'total' => 55, 'from' => 1, 'to' => 50]));

    $this->get(route('business.products.index', ['page' => 2]))->assertInertia(fn (Assert $page) => $page
        ->has('products', 5)
        ->where('products.0.name', 'Item 051')
        ->where('pagination.page', 2)
        ->where('pagination.from', 51));
});

it('counts only the products that match the filters', function () {
    $tools = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Tools']));
    listedProducts(3, $tools, 'Hammer');
    listedProducts(60);

    $this->get(route('business.products.index', ['category_id' => $tools->id]))->assertInertia(fn (Assert $page) => $page
        ->has('products', 3)
        ->where('pagination.total', 3)
        ->where('pagination.last_page', 1));

    $this->get(route('business.products.index', ['q' => 'Item 05']))->assertInertia(fn (Assert $page) => $page
        ->has('products', 10)
        ->where('pagination.total', 10));
});

it('shows the last page rather than failing past the end', function () {
    listedProducts(3);

    // Like every list (App\Support\Http\Pagination): after archiving the
    // last product on a page, the person lands on the page before it.
    $this->get(route('business.products.index', ['page' => 9]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('products', 3)
        ->where('pagination.page', 1)
        ->where('pagination.total', 3));
});
