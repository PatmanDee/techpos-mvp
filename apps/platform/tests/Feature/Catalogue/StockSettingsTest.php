<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
| INV-05, ADR 0027, ADR 0020: on the product form each variant keeps stock
| or not (services do not), and may have a low-stock level in base units.
| Once a variant's stock has moved, its unit stays as it is.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->retail = inBusiness($this->business, fn () => PriceLevel::query()->where('key', 'retail')->sole());
    $this->actingAs($this->owner);
});

/**
 * @param  array<string, mixed>  $variant
 * @return array<string, mixed>
 */
function stockProductForm(array $variant = []): array
{
    return [
        'name' => 'Sugar',
        'category_id' => null,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [[
            'name' => '',
            'sku' => 'SUG',
            'barcodes' => [],
            'cost' => '1.00',
            'unit' => 'kg',
            'prices' => [test()->retail->id => ['USD' => '2.00']],
            ...$variant,
        ]],
    ];
}

function savedVariant(): ProductVariant
{
    return inBusiness(test()->business, fn () => ProductVariant::query()->sole());
}

it('keeps stock by default, with no low-stock level', function () {
    $this->post(route('business.products.store'), stockProductForm())->assertSessionHasNoErrors();

    expect(savedVariant())->track_stock->toBeTrue()->low_stock_at->toBeNull();
});

it('saves a low-stock level, and stock tracking turned off for a service', function () {
    $this->post(route('business.products.store'), stockProductForm(['track_stock' => true, 'low_stock_at' => '2.5']))->assertSessionHasNoErrors();
    expect(savedVariant()->low_stock_at)->toBe('2.500');

    $product = inBusiness($this->business, fn () => Product::query()->sole());
    $this->put(route('business.products.update', $product), stockProductForm(['id' => savedVariant()->id, 'track_stock' => false, 'low_stock_at' => null]))->assertSessionHasNoErrors();

    expect(savedVariant())->track_stock->toBeFalse()->low_stock_at->toBeNull();
});

it('shows them on the form', function () {
    $this->post(route('business.products.store'), stockProductForm(['low_stock_at' => '4']));
    $product = inBusiness($this->business, fn () => Product::query()->sole());

    $this->get(route('business.products.edit', $product))->assertInertia(fn (Assert $page) => $page
        ->where('product.variants.0.track_stock', true)
        ->where('product.variants.0.low_stock_at', '4')
        ->where('product.variants.0.has_stock_movements', false));
});

it('refuses a low-stock level that is not a quantity of the unit', function (string $unit, string $level) {
    $this->post(route('business.products.store'), stockProductForm(['unit' => $unit, 'low_stock_at' => $level]))
        ->assertSessionHasErrors('variants.0.low_stock_at');
})->with([
    'half an item' => ['each', '1.5'],
    'below zero' => ['kg', '-1'],
    'four decimals' => ['kg', '1.2345'],
    'words' => ['kg', 'few'],
]);

it('keeps the unit once stock has moved (ADR 0020)', function () {
    $this->post(route('business.products.store'), stockProductForm());
    $variant = savedVariant();
    $product = inBusiness($this->business, fn () => Product::query()->sole());

    // Before any stock moves, the unit may still change.
    $this->put(route('business.products.update', $product), stockProductForm(['id' => $variant->id, 'unit' => 'g']))->assertSessionHasNoErrors();

    inBusiness($this->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: firstShop($this->business)->id, variantId: $variant->id, quantity: '500', reason: 'opening',
        sourceType: 'adjustment', sourceId: (string) Str::uuid7(), sourceLineId: (string) Str::uuid7(), occurredAt: CarbonImmutable::now(),
    )));

    $this->put(route('business.products.update', $product), stockProductForm(['id' => $variant->id, 'unit' => 'kg']))
        ->assertSessionHasErrors('variants.0.unit');
    $this->put(route('business.products.update', $product), stockProductForm(['id' => $variant->id, 'unit' => 'g', 'low_stock_at' => '100']))
        ->assertSessionHasNoErrors();

    expect(savedVariant())->unit->value->toBe('g')->low_stock_at->toBe('100.000');
});

it('leaves stock settings alone when a CSV import updates the product', function () {
    $this->post(route('business.products.store'), stockProductForm(['track_stock' => false, 'low_stock_at' => '3']));

    // Check the file, then import it, as ProductImportTest does.
    $this->post(route('business.products.import.store'), [
        'file' => UploadedFile::fake()->createWithContent('products.csv', "Name,SKU,Unit,Cost,Retail USD\nSugar,SUG,kg,1.20,2.10\n"),
    ])->assertSessionHasNoErrors();
    $import = inBusiness($this->business, fn () => ProductImport::query()->latest('created_at')->firstOrFail());
    $this->post(route('business.products.import.update', $import))->assertSessionHasNoErrors();

    expect(savedVariant()->cost_minor)->toBe(120);
    expect(savedVariant())->track_stock->toBeFalse()->low_stock_at->toBe('3.000');
});
