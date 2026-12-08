<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Models\User;

/*
| Spec 13.4 (merchants can export their data), ADR 0024: the products list
| downloads as a CSV with the import template's columns (ADR 0022), one row
| per variant with its first pack, so the file can be edited and imported
| again. It exports the products the list's filters choose. Costs are left
| empty for people who may not see them.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * The downloaded CSV as rows keyed by the header.
 *
 * @return array{header: list<string>, rows: list<array<string, string>>}
 */
function exportedCsv(array $query = []): array
{
    $response = test()->get(route('business.products.export', $query));
    $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $lines = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim($response->streamedContent())) ?: []);
    $header = array_shift($lines);

    return ['header' => $header, 'rows' => array_map(fn (array $cells) => array_combine($header, $cells), $lines)];
}

/**
 * Bread: two variants; the first has two barcodes, a cost and two packs.
 */
function breadForExport(?Category $category = null): Product
{
    return inBusiness(test()->business, function () use ($category) {
        $retail = PriceLevel::query()->where('key', 'retail')->sole();
        $product = Product::query()->create(['name' => 'Bread', 'category_id' => $category?->id, 'tax_category' => 'zero_rated', 'available_for_sale' => true]);
        $loaf = ProductVariant::query()->create(['product_id' => $product->id, 'name' => 'White', 'sku' => 'BRD-W', 'position' => 0, 'cost_minor' => 95, 'unit' => 'each', 'open_price' => false]);
        $brown = ProductVariant::query()->create(['product_id' => $product->id, 'name' => 'Brown', 'sku' => 'BRD-B', 'position' => 1, 'unit' => 'each', 'open_price' => true]);
        VariantBarcode::query()->create(['variant_id' => $loaf->id, 'barcode' => '6001234567892']);
        VariantBarcode::query()->create(['variant_id' => $loaf->id, 'barcode' => '96385074']);
        VariantPrice::query()->create(['variant_id' => $loaf->id, 'price_level_id' => $retail->id, 'currency' => 'USD', 'price_minor' => 125]);
        VariantPrice::query()->create(['variant_id' => $brown->id, 'price_level_id' => $retail->id, 'currency' => 'USD', 'price_minor' => 140]);
        $tray = VariantPack::query()->create(['variant_id' => $loaf->id, 'name' => 'Tray', 'factor' => '12', 'sold' => true, 'bought' => true, 'position' => 0]);
        VariantPack::query()->create(['variant_id' => $loaf->id, 'name' => 'Crate', 'factor' => '48', 'sold' => true, 'bought' => true, 'position' => 1]);
        VariantBarcode::query()->create(['variant_id' => $loaf->id, 'pack_id' => $tray->id, 'barcode' => '12345670']);
        VariantPrice::query()->create(['variant_id' => $loaf->id, 'pack_id' => $tray->id, 'price_level_id' => $retail->id, 'currency' => 'USD', 'price_minor' => 1400]);

        return $product;
    });
}

it('downloads the products with the import template\'s columns', function () {
    $category = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Bakery']));
    breadForExport($category);

    $csv = exportedCsv();

    $template = str_getcsv(trim($this->get(route('business.products.import.template'))->streamedContent()), ',', '"', '');

    expect($csv['header'])->toBe($template)
        ->and($csv['rows'])->toHaveCount(3);

    [$white, $crate, $brown] = $csv['rows'];

    expect($white)->toMatchArray([
        'Name' => 'Bread',
        'Variant' => 'White',
        'Category' => 'Bakery',
        'SKU' => 'BRD-W',
        'Barcodes' => '6001234567892 96385074',
        'Unit' => 'each',
        'Cost' => '0.95',
        'Price at till' => 'no',
        'Retail USD' => '1.25',
        'Pack name' => 'Tray',
        'Pack size' => '12',
        'Pack barcode' => '12345670',
        'Pack Retail USD' => '14.00',
    ]);

    // A second pack of the same variant is on its own row, naming the variant.
    expect($crate)->toMatchArray(['Name' => 'Bread', 'Variant' => 'White', 'SKU' => 'BRD-W', 'Barcodes' => '', 'Cost' => '', 'Retail USD' => '', 'Pack name' => 'Crate', 'Pack size' => '48'])
        ->and($brown)->toMatchArray(['Variant' => 'Brown', 'SKU' => 'BRD-B', 'Cost' => '', 'Price at till' => 'yes', 'Retail USD' => '1.40', 'Pack name' => '']);
});

it('exports only the products the filters choose', function () {
    breadForExport();
    inBusiness($this->business, function () {
        $product = Product::query()->create(['name' => 'Milk', 'tax_category' => 'standard', 'available_for_sale' => true]);
        ProductVariant::query()->create(['product_id' => $product->id, 'sku' => 'MLK', 'position' => 0]);
        $old = Product::query()->create(['name' => 'Old soap', 'tax_category' => 'standard', 'available_for_sale' => true]);
        ProductVariant::query()->create(['product_id' => $old->id, 'sku' => 'SOAP', 'position' => 0]);
        $old->forceFill(['archived_at' => now()])->save();
    });

    expect(array_column(exportedCsv(['q' => 'milk'])['rows'], 'Name'))->toBe(['Milk'])
        ->and(array_values(array_unique(array_column(exportedCsv()['rows'], 'Name'))))->toBe(['Bread', 'Milk'])
        ->and(array_column(exportedCsv(['archived' => 1])['rows'], 'Name'))->toBe(['Old soap']);
});

it('leaves costs out for someone who may not see them', function () {
    breadForExport();
    $role = inBusiness($this->business, fn () => app(ManageRoles::class)->create(new RoleDefinition(
        name: 'Product clerk',
        permissions: [Permission::AccessBackOffice, Permission::ManageCatalogue],
        maxDiscountPercent: '0',
        refundLimit: null,
    )));
    $clerk = User::factory()->create();
    $membership = addMember($this->business, $clerk);
    inBusiness($this->business, fn () => Membership::query()->whereKey($membership->id)->update(['role_id' => $role->id]));

    $this->actingAs($clerk);

    expect(array_unique(array_column(exportedCsv()['rows'], 'Cost')))->toBe(['']);
});

it('keeps a spreadsheet from running text as a formula', function () {
    inBusiness($this->business, function () {
        $product = Product::query()->create(['name' => '=HYPERLINK("http://evil.test")', 'tax_category' => 'standard', 'available_for_sale' => true]);
        ProductVariant::query()->create(['product_id' => $product->id, 'sku' => 'EVIL', 'position' => 0]);
    });

    expect(exportedCsv()['rows'][0]['Name'])->toBe('\'=HYPERLINK("http://evil.test")');
});

it('is refused to someone who may not manage products', function () {
    $accountant = User::factory()->create();
    addMember($this->business, $accountant, SystemRole::Accountant);

    $this->actingAs($accountant)->get(route('business.products.export'))->assertForbidden();
});
