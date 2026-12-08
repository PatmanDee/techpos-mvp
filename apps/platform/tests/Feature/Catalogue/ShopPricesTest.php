<?php

use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| LOC-01, PRD-10, ADR 0021: a shop may have its own price for a price level
| and currency, on a single or a pack. It replaces the business's price for
| that level and currency in that shop only; every other price still comes
| from the business, and the usual lookup rule runs on top (shared vectors
| in test-vectors/shop-prices.json). Every shop price change is in the
| price history with the shop named, and counted in the product's audit
| entry.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    [$this->retail, $this->wholesale, $this->mbare, $this->avondale] = inBusiness($this->business, fn () => [
        PriceLevel::query()->where('key', 'retail')->sole(),
        PriceLevel::query()->where('key', 'wholesale')->sole(),
        Store::query()->where('code', 'MBR1')->sole(),
        Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']),
    ]);
    $this->actingAs($this->owner);
});

/**
 * Cement at USD 2.40 for the business; Avondale sells it at USD 2.60.
 *
 * @param  array<string, mixed>  $variant
 */
function shopPriceForm(array $variant = []): array
{
    return [
        'name' => 'Cement 50kg',
        'category_id' => null,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [[
            'name' => '',
            'sku' => 'CEM50',
            'barcodes' => [],
            'cost' => '2.00',
            'prices' => [test()->retail->id => ['USD' => '2.40']],
            'shop_prices' => [test()->avondale->id => [test()->retail->id => ['USD' => '2.60']]],
            ...$variant,
        ]],
    ];
}

function saveShopPriced(array $variant = [], ?Product $product = null): TestResponse
{
    return $product === null
        ? test()->post(route('business.products.store'), shopPriceForm($variant))
        : test()->put(route('business.products.update', $product), shopPriceForm($variant));
}

function shopPricedProduct(): Product
{
    return inBusiness(test()->business, fn () => Product::query()->with('variants')->sole());
}

/**
 * @return list<array{store: string|null, level: string, currency: string, minor: int}>
 */
function storedPrices(): array
{
    return inBusiness(test()->business, fn () => VariantPrice::query()->orderBy('price_minor')->get()
        ->map(fn (VariantPrice $price): array => ['store' => $price->store_id, 'level' => $price->price_level_id, 'currency' => $price->currency, 'minor' => $price->price_minor])
        ->values()->all());
}

it('stores a shop price beside the business price', function () {
    saveShopPriced()->assertSessionHasNoErrors();

    expect(storedPrices())->toBe([
        ['store' => null, 'level' => $this->retail->id, 'currency' => 'USD', 'minor' => 240],
        ['store' => $this->avondale->id, 'level' => $this->retail->id, 'currency' => 'USD', 'minor' => 260],
    ]);
});

it('keeps the business prices apart from the shop prices on the variant', function () {
    saveShopPriced()->assertSessionHasNoErrors();

    $variant = inBusiness($this->business, fn () => shopPricedProduct()->variants->sole()->load(['prices', 'shopPrices']));

    expect($variant->prices->pluck('price_minor')->all())->toBe([240])
        ->and($variant->shopPrices->pluck('price_minor')->all())->toBe([260]);
});

it('writes each shop price change to the price history with the shop', function () {
    saveShopPriced()->assertSessionHasNoErrors();
    $product = shopPricedProduct();

    saveShopPriced(['id' => $product->variants->sole()->id, 'shop_prices' => [$this->avondale->id => [$this->retail->id => ['USD' => '2.75']]]], $product)
        ->assertSessionHasNoErrors();

    $changes = inBusiness($this->business, fn () => PriceChange::query()->whereNotNull('store_id')->orderBy('created_at')->orderBy('new_minor')->get());

    expect($changes->map(fn (PriceChange $change): array => [$change->store_id, $change->old_minor, $change->new_minor])->all())->toBe([
        [$this->avondale->id, null, 260],
        [$this->avondale->id, 260, 275],
    ])->and(audited($this->business, 'product.updated')->after)->toMatchArray(['shop_price_changes' => 1, 'price_changes' => 0]);
});

it('removes a cleared shop price, so the shop sells at the business price again', function () {
    saveShopPriced()->assertSessionHasNoErrors();
    $product = shopPricedProduct();

    saveShopPriced(['id' => $product->variants->sole()->id, 'shop_prices' => [$this->avondale->id => [$this->retail->id => ['USD' => '']]]], $product)
        ->assertSessionHasNoErrors();

    $last = inBusiness($this->business, fn () => PriceChange::query()->whereNotNull('store_id')->where('old_minor', 260)->sole());

    expect(storedPrices())->toBe([['store' => null, 'level' => $this->retail->id, 'currency' => 'USD', 'minor' => 240]])
        ->and($last->new_minor)->toBeNull();
});

it('stores a shop price for a pack', function () {
    saveShopPriced([
        'shop_prices' => [],
        'packs' => [[
            'name' => 'Pallet',
            'factor' => '40',
            'sold' => true,
            'bought' => true,
            'barcodes' => [],
            'prices' => [],
            'shop_prices' => [$this->avondale->id => [$this->retail->id => ['USD' => '90.00']]],
        ]],
    ])->assertSessionHasNoErrors();

    $price = inBusiness($this->business, fn () => VariantPrice::query()->whereNotNull('store_id')->sole());

    expect($price->pack_id)->not->toBeNull()
        ->and($price->store_id)->toBe($this->avondale->id)
        ->and($price->price_minor)->toBe(9000);
});

it('refuses a shop of another business', function () {
    $other = createBusiness('Elsewhere', 'ELS1');
    $theirs = inBusiness($other, fn () => Store::query()->sole());
    inBusiness($this->business);

    saveShopPriced(['shop_prices' => [$theirs->id => [$this->retail->id => ['USD' => '2.60']]]])
        ->assertSessionHasErrors('variants.0.shop_prices');

    expect(inBusiness($this->business, fn () => Product::query()->count()))->toBe(0);
});

it('refuses an archived shop', function () {
    inBusiness($this->business, fn () => $this->avondale->forceFill(['archived_at' => now()])->save());

    saveShopPriced()->assertSessionHasErrors('variants.0.shop_prices');
});

it('refuses a shop price in a currency the business does not price in', function () {
    saveShopPriced(['shop_prices' => [$this->avondale->id => [$this->retail->id => ['ZAR' => '40.00']]]])
        ->assertSessionHasErrors("variants.0.shop_prices.{$this->avondale->id}.{$this->retail->id}");
});

it('shows the shops and their prices on the product form when the business has two or more', function () {
    saveShopPriced()->assertSessionHasNoErrors();
    $product = shopPricedProduct();

    $this->get(route('business.products.edit', $product))->assertInertia(fn (Assert $page) => $page
        ->where('shops', [
            ['id' => $this->avondale->id, 'name' => 'Avondale', 'code' => 'AVD1'],
            ['id' => $this->mbare->id, 'name' => 'Main shop', 'code' => 'MBR1'],
        ])
        ->where('product.variants.0.prices', [$this->retail->id => ['USD' => '2.40']])
        ->where('product.variants.0.shop_prices', [$this->avondale->id => [$this->retail->id => ['USD' => '2.60']]])
        ->where('history.0.shop', 'Avondale'));
});

it('offers no shop prices to a business with one shop', function () {
    inBusiness($this->business, fn () => $this->avondale->forceFill(['archived_at' => now()])->save());

    $this->get(route('business.products.create'))->assertInertia(fn (Assert $page) => $page->where('shops', []));
});
