<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| ADR 0003, ADR 0017: every catalogue table is a tenant table. Another
| business's rows cannot be read, changed or created, through Eloquent or
| raw SQL. The price history is append-only.
*/

beforeEach(function () {
    $owner = User::factory()->withTwoFactor()->create();
    $this->a = createBusiness('Shop A', 'HRE1');
    $this->b = createBusiness('Shop B', 'BYO1', $owner);

    $retail = inBusiness($this->b, fn () => PriceLevel::query()->where('key', 'retail')->sole());
    $this->actingAs($owner)->post(route('business.products.store'), [
        'name' => 'Theirs',
        'category_id' => null,
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [['name' => '', 'sku' => '', 'barcodes' => ['6001234567899'], 'cost' => '1.00', 'prices' => [$retail->id => ['USD' => '2.00']]]],
    ])->assertSessionHasNoErrors();
    inBusiness($this->b, fn () => Category::query()->create(['name' => 'Theirs']));

    app(TenantContext::class)->forget();
    inBusiness($this->a);
});

it('hides every catalogue row of another business', function (string $model, string $table) {
    $own = in_array($table, ['price_levels'], true) ? 2 : 0;

    expect($model::query()->count())->toBe($own)
        ->and(count(DB::select("select id from {$table} where business_id = ?", [$this->b->id])))->toBe(0);
})->with([
    [Category::class, 'categories'],
    [PriceLevel::class, 'price_levels'],
    [Product::class, 'products'],
    [ProductVariant::class, 'product_variants'],
    [VariantBarcode::class, 'variant_barcodes'],
    [VariantPrice::class, 'variant_prices'],
    [PriceChange::class, 'price_changes'],
]);

it('refuses to write a row for another business, even with raw SQL', function () {
    DB::transaction(fn () => DB::insert(
        "insert into categories (id, business_id, name, created_at, updated_at) values (gen_random_uuid(), ?, 'Planted', now(), now())",
        [$this->b->id],
    ));
})->throws(QueryException::class, 'row-level security');

it('cannot change another business\'s prices', function () {
    expect(DB::update('update variant_prices set price_minor = 1'))->toBe(0);

    inBusiness($this->b, fn () => expect(VariantPrice::query()->sole()->price_minor)->toBe(200));
});

it('never changes the price history', function () {
    inBusiness($this->b, function () {
        $change = PriceChange::query()->firstOrFail();

        expect(fn () => $change->forceFill(['new_minor' => 1])->save())->toThrow(LogicException::class)
            ->and(fn () => DB::transaction(fn () => DB::delete('delete from price_changes')))->toThrow(QueryException::class, 'append-only');
    });
});

// LOC-01, ADR 0021: a shop price names a shop of its own business only.
it('refuses a shop price for a shop of another business', function () {
    $theirShop = inBusiness($this->a, fn () => DB::scalar('select id from stores limit 1'));

    inBusiness($this->b, function () use ($theirShop) {
        $price = VariantPrice::query()->sole();

        DB::transaction(fn () => DB::insert(
            'insert into variant_prices (id, business_id, variant_id, price_level_id, currency, price_minor, store_id, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, ?, 260, ?, now(), now())',
            [$this->b->id, $price->variant_id, $price->price_level_id, 'USD', $theirShop],
        ));
    });
})->throws(QueryException::class, 'foreign key');

// MIG-03, ADR 0022: product imports are a tenant table.
it('hides another business\'s product imports and refuses to write one', function () {
    inBusiness($this->b, fn () => ProductImport::query()->create(['file_name' => 'theirs.csv', 'status' => 'previewed']));
    inBusiness($this->a);

    expect(ProductImport::query()->count())->toBe(0)
        ->and(count(DB::select('select id from product_imports where business_id = ?', [$this->b->id])))->toBe(0);

    DB::transaction(fn () => DB::insert(
        "insert into product_imports (id, business_id, file_name, status, created_at, updated_at) values (gen_random_uuid(), ?, 'planted.csv', 'previewed', now(), now())",
        [$this->b->id],
    ));
})->throws(QueryException::class, 'row-level security');
