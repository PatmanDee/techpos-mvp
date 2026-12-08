<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PRD-14, PRD-10, LOC-01, ADR 0021: change the prices and categories of many
| products at once.
| - Choose products on the list (or every product matching the filters),
|   then what to change: the category, and a price for one level and
|   currency, for the business or for one shop.
| - A price goes up or down by a percentage or an amount, rounded to a step
|   chosen in the form, or is set to an exact amount. Only typed prices
|   change by a percentage or amount; a variant without one is skipped and
|   counted, as is one the change would take to zero or below.
| - Packs' own typed prices change by the same rule when asked.
| - A business-wide change leaves shop prices alone and says how many. A
|   shop change starts from the shop's price, else the business price, and
|   is saved as the shop's price.
| - A preview changes nothing. Applying writes every price change to the
|   price history and one audit entry.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    [$this->retail, $this->wholesale, $this->avondale] = inBusiness($this->business, fn () => [
        PriceLevel::query()->where('key', 'retail')->sole(),
        PriceLevel::query()->where('key', 'wholesale')->sole(),
        Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']),
    ]);
    $this->actingAs($this->owner);
});

/**
 * Adds a product through the product form, with one variant.
 *
 * @param  array<string, array<string, string>>  $prices  By level id, then currency.
 * @param  array<string, mixed>  $variant
 */
function bulkItem(string $name, array $prices, array $variant = [], ?string $categoryId = null): Product
{
    test()->post(route('business.products.store'), [
        'name' => $name,
        'category_id' => $categoryId,
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [[
            'name' => '',
            'sku' => '',
            'barcodes' => [],
            'cost' => '',
            'prices' => $prices,
            ...$variant,
        ]],
    ])->assertSessionHasNoErrors();

    return inBusiness(test()->business, fn () => Product::query()->where('name', $name)->sole());
}

/**
 * A bulk edit of the given products: by default, raise Retail USD by 5%
 * to the nearest 0.05.
 *
 * @param  list<Product>  $products
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bulkForm(array $products, array $overrides = []): array
{
    return [
        'product_ids' => array_map(fn (Product $product) => $product->id, $products),
        'all' => false,
        'category_change' => false,
        'category_id' => null,
        'price_change' => true,
        'level_id' => test()->retail->id,
        'currency' => 'USD',
        'shop_id' => null,
        'mode' => 'percent',
        'direction' => 'raise',
        'value' => '5',
        'step' => '0.05',
        'rounding' => 'nearest',
        'packs' => false,
        ...$overrides,
    ];
}

function applyBulk(array $form): TestResponse
{
    return test()->post(route('business.products.bulk.update'), $form);
}

/**
 * The stored price of a product's only variant (or its pack), in minor units.
 */
function bulkPrice(Product $product, string $levelId, string $currency = 'USD', ?string $shopId = null, bool $pack = false): ?int
{
    return inBusiness(test()->business, fn () => VariantPrice::query()
        ->where('variant_id', ProductVariant::query()->where('product_id', $product->id)->sole()->id)
        ->where('price_level_id', $levelId)
        ->where('currency', $currency)
        ->when($shopId === null, fn ($query) => $query->whereNull('store_id'), fn ($query) => $query->where('store_id', $shopId))
        ->when($pack, fn ($query) => $query->whereNotNull('pack_id'), fn ($query) => $query->whereNull('pack_id'))
        ->first()?->price_minor);
}

describe('changing prices', function () {
    it('raises the chosen products\' Retail prices by a percentage, rounded to the step', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);
        $nails = bulkItem('Nails', [$this->retail->id => ['USD' => '1.99']]);
        $wire = bulkItem('Wire', [$this->retail->id => ['USD' => '3.00']]);

        applyBulk(bulkForm([$cement, $nails]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.products.index'))
            ->assertInertiaFlash('toast.type', 'success');

        // 2.52 to 2.50; 2.0895 to 2.10; Wire was not chosen.
        expect(bulkPrice($cement, $this->retail->id))->toBe(250)
            ->and(bulkPrice($nails, $this->retail->id))->toBe(210)
            ->and(bulkPrice($wire, $this->retail->id))->toBe(300);
    });

    it('writes every change to the price history and one audit entry', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);
        $nails = bulkItem('Nails', [$this->retail->id => ['USD' => '1.99']]);

        applyBulk(bulkForm([$cement, $nails]))->assertSessionHasNoErrors();

        $changes = inBusiness($this->business, fn () => PriceChange::query()->where('old_minor', '!=', null)->orderBy('old_minor')->get());

        expect($changes->map(fn (PriceChange $change) => [$change->old_minor, $change->new_minor, $change->changed_by_user_id])->all())->toBe([
            [199, 210, $this->owner->id],
            [240, 250, $this->owner->id],
        ])->and(audited($this->business, 'product.bulk_updated')->after)->toMatchArray([
            'products' => 2,
            'level' => 'Retail',
            'currency' => 'USD',
            'shop' => null,
            'mode' => 'percent',
            'direction' => 'raise',
            'value' => '5',
            'step' => '0.05',
            'rounding' => 'nearest',
            'prices_changed' => 2,
            'category' => null,
        ]);
    });

    it('lowers by an amount', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);

        applyBulk(bulkForm([$cement], ['mode' => 'amount', 'direction' => 'lower', 'value' => '0.25', 'step' => '0.01']))->assertSessionHasNoErrors();

        expect(bulkPrice($cement, $this->retail->id))->toBe(215);
    });

    it('rounds up or down when asked', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);

        applyBulk(bulkForm([$cement], ['rounding' => 'up']))->assertSessionHasNoErrors();

        expect(bulkPrice($cement, $this->retail->id))->toBe(255);
    });

    it('changes another level and currency', function () {
        $cement = bulkItem('Cement', [
            $this->retail->id => ['USD' => '2.40', 'ZWG' => '95.00'],
            $this->wholesale->id => ['ZWG' => '90.00'],
        ]);

        applyBulk(bulkForm([$cement], ['level_id' => $this->wholesale->id, 'currency' => 'ZWG', 'value' => '10', 'step' => '1.00']))->assertSessionHasNoErrors();

        expect(bulkPrice($cement, $this->wholesale->id, 'ZWG'))->toBe(9900)
            ->and(bulkPrice($cement, $this->retail->id, 'ZWG'))->toBe(9500);
    });

    it('skips a variant without a typed price at that level, and one the change would take to zero', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40'], $this->wholesale->id => ['USD' => '2.00']]);
        $nails = bulkItem('Nails', [$this->retail->id => ['USD' => '1.99']]);
        $cheap = bulkItem('Washer', [$this->retail->id => ['USD' => '0.20'], $this->wholesale->id => ['USD' => '0.20']]);

        $this->post(route('business.products.bulk.preview'), bulkForm([$cement, $nails, $cheap], [
            'level_id' => $this->wholesale->id, 'mode' => 'amount', 'direction' => 'lower', 'value' => '0.50', 'step' => '0.01',
        ]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_preview.counts.prices_changed', 1)
            ->assertInertiaFlash('bulk_preview.counts.no_price', 1)
            ->assertInertiaFlash('bulk_preview.counts.would_be_free', 1);
    });

    it('sets an exact price, adding it where there was none', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40'], $this->wholesale->id => ['USD' => '2.20']]);
        $nails = bulkItem('Nails', [$this->retail->id => ['USD' => '1.99']]);

        applyBulk(bulkForm([$cement, $nails], ['level_id' => $this->wholesale->id, 'mode' => 'exact', 'direction' => null, 'value' => '2.00', 'step' => null, 'rounding' => null]))
            ->assertSessionHasNoErrors();

        expect(bulkPrice($cement, $this->wholesale->id))->toBe(200)
            ->and(bulkPrice($nails, $this->wholesale->id))->toBe(200);
    });

    it('changes packs\' own typed prices only when asked', function () {
        $coke = bulkItem('Coke', [$this->retail->id => ['USD' => '0.50']], ['packs' => [
            ['name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => [$this->retail->id => ['USD' => '10.00']]],
        ]]);

        applyBulk(bulkForm([$coke], ['value' => '10']))->assertSessionHasNoErrors();

        expect(bulkPrice($coke, $this->retail->id))->toBe(55)
            ->and(bulkPrice($coke, $this->retail->id, pack: true))->toBe(1000);

        applyBulk(bulkForm([$coke], ['value' => '10', 'packs' => true]))->assertSessionHasNoErrors();

        expect(bulkPrice($coke, $this->retail->id))->toBe(60)
            ->and(bulkPrice($coke, $this->retail->id, pack: true))->toBe(1100);
    });

    it('leaves shop prices alone in a business-wide change and says how many', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']], ['shop_prices' => [$this->avondale->id => [$this->retail->id => ['USD' => '2.60']]]]);

        $this->post(route('business.products.bulk.preview'), bulkForm([$cement]))
            ->assertInertiaFlash('bulk_preview.counts.shop_prices_kept', 1);

        applyBulk(bulkForm([$cement]))->assertSessionHasNoErrors();

        expect(bulkPrice($cement, $this->retail->id))->toBe(250)
            ->and(bulkPrice($cement, $this->retail->id, shopId: $this->avondale->id))->toBe(260);
    });

    it('changes one shop\'s prices from its own price, else the business price', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']], ['shop_prices' => [$this->avondale->id => [$this->retail->id => ['USD' => '2.60']]]]);
        $nails = bulkItem('Nails', [$this->retail->id => ['USD' => '2.00']]);

        applyBulk(bulkForm([$cement, $nails], ['shop_id' => $this->avondale->id, 'value' => '10']))->assertSessionHasNoErrors();

        $history = inBusiness($this->business, fn () => PriceChange::query()->where('store_id', $this->avondale->id)->where('old_minor', 260)->sole());

        // 2.86 to 2.85; 2.20 for Nails in Avondale only.
        expect(bulkPrice($cement, $this->retail->id, shopId: $this->avondale->id))->toBe(285)
            ->and(bulkPrice($nails, $this->retail->id, shopId: $this->avondale->id))->toBe(220)
            ->and(bulkPrice($cement, $this->retail->id))->toBe(240)
            ->and(bulkPrice($nails, $this->retail->id))->toBe(200)
            ->and($history->new_minor)->toBe(285)
            ->and(audited($this->business, 'product.bulk_updated')->after)->toMatchArray(['shop' => 'AVD1']);
    });
});

describe('the preview', function () {
    it('changes nothing and shows each change', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);

        $this->post(route('business.products.bulk.preview'), bulkForm([$cement]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_preview.counts.products', 1)
            ->assertInertiaFlash('bulk_preview.counts.prices_changed', 1)
            ->assertInertiaFlash('bulk_preview.rows.0', [
                'product' => 'Cement',
                'variant' => null,
                'pack' => null,
                'old' => '2.40',
                'new' => '2.50',
                'below_cost' => false,
            ]);

        expect(bulkPrice($cement, $this->retail->id))->toBe(240)
            ->and(inBusiness($this->business, fn () => PriceChange::query()->count()))->toBe(1);
    });

    it('counts prices that would be below cost, for people who see costs', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']], ['cost' => '2.30']);

        $this->post(route('business.products.bulk.preview'), bulkForm([$cement], ['direction' => 'lower', 'value' => '10']))
            ->assertInertiaFlash('bulk_preview.counts.below_cost', 1)
            ->assertInertiaFlash('bulk_preview.rows.0.below_cost', true);
    });
});

describe('changing categories', function () {
    it('sets and clears the category of the chosen products', function () {
        [$tools, $paint] = inBusiness($this->business, fn () => [
            Category::query()->create(['name' => 'Tools']),
            Category::query()->create(['name' => 'Paint']),
        ]);
        $hammer = bulkItem('Hammer', [$this->retail->id => ['USD' => '5.00']], categoryId: $paint->id);
        $saw = bulkItem('Saw', [$this->retail->id => ['USD' => '9.00']]);

        applyBulk(bulkForm([$hammer, $saw], ['price_change' => false, 'category_change' => true, 'category_id' => $tools->id]))
            ->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => Product::query()->orderBy('name')->pluck('category_id')->all()))->toBe([$tools->id, $tools->id])
            ->and(audited($this->business, 'product.bulk_updated')->after)->toMatchArray(['category' => 'Tools', 'categories_changed' => 2, 'prices_changed' => 0]);

        applyBulk(bulkForm([$hammer], ['price_change' => false, 'category_change' => true, 'category_id' => null]))->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => Product::query()->whereKey($hammer->id)->sole()->category_id))->toBeNull();
    });

    it('changes the category and prices together', function () {
        $tools = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Tools']));
        $hammer = bulkItem('Hammer', [$this->retail->id => ['USD' => '5.00']]);

        applyBulk(bulkForm([$hammer], ['category_change' => true, 'category_id' => $tools->id]))->assertSessionHasNoErrors();

        expect(bulkPrice($hammer, $this->retail->id))->toBe(525)
            ->and(inBusiness($this->business, fn () => Product::query()->sole()->category_id))->toBe($tools->id);
    });

    it('refuses an archived category', function () {
        $category = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Old'])->forceFill(['archived_at' => now()]));
        inBusiness($this->business, fn () => $category->save());
        $hammer = bulkItem('Hammer', [$this->retail->id => ['USD' => '5.00']]);

        applyBulk(bulkForm([$hammer], ['price_change' => false, 'category_change' => true, 'category_id' => $category->id]))
            ->assertSessionHasErrors('category_id');
    });
});

describe('choosing products', function () {
    it('changes every product matching the filters, on every page', function () {
        $tools = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Tools']));

        inBusiness($this->business, function () use ($tools) {
            for ($i = 1; $i <= 60; $i++) {
                $product = Product::query()->create(['name' => sprintf('Bolt %02d', $i), 'category_id' => $tools->id, 'tax_category' => 'standard', 'available_for_sale' => true]);
                $variant = ProductVariant::query()->create(['product_id' => $product->id, 'sku' => sprintf('BOLT-%02d', $i), 'position' => 0]);
                VariantPrice::query()->create(['variant_id' => $variant->id, 'price_level_id' => $this->retail->id, 'currency' => 'USD', 'price_minor' => 100]);
            }
        });
        $other = bulkItem('Paint', [$this->retail->id => ['USD' => '1.00']]);

        applyBulk(bulkForm([], ['product_ids' => [], 'all' => true, 'q' => '', 'filter_category_id' => $tools->id]))->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => VariantPrice::query()->where('price_minor', 105)->count()))->toBe(60)
            ->and(bulkPrice($other, $this->retail->id))->toBe(100);
    });

    it('refuses a choice that includes an archived product', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);
        $this->post(route('business.products.archive', $cement));

        applyBulk(bulkForm([$cement]))->assertSessionHasErrors('product_ids');

        expect(bulkPrice($cement, $this->retail->id))->toBe(240);
    });

    it('refuses products of another business', function () {
        $other = createBusiness('Elsewhere', 'ELS1');
        $theirs = inBusiness($other, function () {
            $product = Product::query()->create(['name' => 'Theirs', 'tax_category' => 'standard', 'available_for_sale' => true]);
            ProductVariant::query()->create(['product_id' => $product->id, 'sku' => 'T1', 'position' => 0]);

            return $product;
        });
        inBusiness($this->business);

        applyBulk(bulkForm([$theirs]))->assertSessionHasErrors('product_ids');
    });

    it('needs something to change', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);

        applyBulk(bulkForm([$cement], ['price_change' => false, 'category_change' => false]))->assertSessionHasErrors('price_change');
    });

    it('refuses a percentage or amount that is not a number', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);

        applyBulk(bulkForm([$cement], ['value' => '5%']))->assertSessionHasErrors('value');
        applyBulk(bulkForm([$cement], ['value' => '0']))->assertSessionHasErrors('value');
        applyBulk(bulkForm([$cement], ['step' => '0.001']))->assertSessionHasErrors('step');
        applyBulk(bulkForm([$cement], ['currency' => 'ZAR']))->assertSessionHasErrors('currency');
    });
});

describe('the bulk edit page', function () {
    it('shows the chosen products, levels, currencies, shops and steps', function () {
        $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);
        $nails = bulkItem('Nails', [$this->retail->id => ['USD' => '1.99']]);

        $this->get(route('business.products.bulk', ['ids' => [$cement->id, $nails->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/products/bulk')
                ->where('selection.count', 2)
                ->where('selection.names', ['Cement', 'Nails'])
                ->where('currencies', ['USD', 'ZWG'])
                ->has('priceLevels', 2)
                ->where('shops.0.code', 'AVD1')
                ->where('steps.USD.0', '0.01'));
    });

    it('counts every product matching the filters', function () {
        bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);
        bulkItem('Nails', [$this->retail->id => ['USD' => '1.99']]);

        $this->get(route('business.products.bulk', ['all' => 1, 'q' => 'ce']))
            ->assertInertia(fn (Assert $page) => $page->where('selection.count', 1)->where('selection.all', true));
    });
});

it('is only for people who manage the catalogue', function () {
    $accountant = User::factory()->create(['password' => 'password']);
    addMember($this->business, $accountant, SystemRole::Accountant);
    $cement = bulkItem('Cement', [$this->retail->id => ['USD' => '2.40']]);

    $this->actingAs($accountant);

    $this->get(route('business.products.bulk', ['ids' => [$cement->id]]))->assertForbidden();
    applyBulk(bulkForm([$cement]))->assertForbidden();
});
