<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Shared\Models\SharedProduct;
use App\Domain\Catalogue\Shared\SharedProductSource;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
| MIG-01, ADR 0023: typing or scanning a barcode on the product form asks
| the shared catalogue. A published entry prefills the name (brand, name
| and size) and a category of the same name, when the business has one.
| A barcode the business already uses names its product instead. Only
| people who add products (catalogue.manage) may ask.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Grocer', 'MBR1', $this->owner);
    SharedProduct::query()->create([
        'barcode' => '6001234567899', 'name' => 'Orange Crush', 'brand' => 'Mazoe', 'size' => '2L',
        'category_name' => 'Cold drinks', 'status' => SharedProductStatus::Published, 'source' => SharedProductSource::Operator,
    ]);
    $this->actingAs($this->owner);
});

function lookUpBarcode(string $barcode): TestResponse
{
    return test()->getJson(route('business.catalogue.barcode', ['barcode' => $barcode]));
}

it('prefills from a published entry, with the business\'s category of the same name', function () {
    $category = inBusiness($this->business, fn () => Category::query()->create(['name' => 'COLD DRINKS']));

    lookUpBarcode('6001234567899')->assertOk()->assertExactJson([
        'status' => 'found',
        'name' => 'Mazoe Orange Crush 2L',
        'category_id' => $category->id,
        'category_name' => 'Cold drinks',
    ]);
});

it('names the category without choosing one when the business has none of that name', function () {
    inBusiness($this->business, fn () => Category::query()->create(['name' => 'Cold drinks'])->forceFill(['archived_at' => now()])->save());

    lookUpBarcode('6001234567899')->assertOk()->assertJson(['status' => 'found', 'category_id' => null, 'category_name' => 'Cold drinks']);
});

it('says which product already has the barcode instead', function () {
    $retailId = inBusiness($this->business, fn () => PriceLevel::query()->where('key', 'retail')->sole()->id);
    $this->post(route('business.products.store'), [
        'name' => 'Our crush', 'category_id' => null, 'description' => '', 'tax_category' => 'standard', 'available_for_sale' => true,
        'variants' => [['name' => '', 'sku' => '', 'barcodes' => ['6001234567899'], 'cost' => '', 'prices' => [$retailId => ['USD' => '1.00']]]],
    ])->assertSessionHasNoErrors();
    $productId = inBusiness($this->business, fn () => Product::query()->sole()->id);

    lookUpBarcode('6001234567899')->assertOk()->assertExactJson([
        'status' => 'taken',
        'product' => ['id' => $productId, 'name' => 'Our crush'],
    ]);
});

it('knows nothing of a rejected entry, an unknown barcode or a code that is not shared', function (string $barcode) {
    SharedProduct::query()->create(['barcode' => '6009876543219', 'name' => 'Wrong', 'status' => SharedProductStatus::Rejected, 'source' => SharedProductSource::Agreement]);

    lookUpBarcode($barcode)->assertOk()->assertExactJson(['status' => 'unknown']);
})->with(['6009876543219', '6001112223336', '2001234567893', 'SHOP-1']);

it('is only for people who add products', function () {
    $accountant = User::factory()->create();
    addMember($this->business, $accountant, SystemRole::Accountant);

    $this->actingAs($accountant);
    lookUpBarcode('6001234567899')->assertForbidden();
});
