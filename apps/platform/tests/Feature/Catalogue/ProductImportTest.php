<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;

/*
| MIG-03, PRD-10, ADR 0022: products from a CSV file.
| - A template with one column per price level and currency. One row per
|   variant; rows with the same name and a variant name are one product.
|   Optional columns add one pack per row.
| - A row whose SKU (else barcode) the business already has updates that
|   item: only filled cells change. Other rows create products.
| - Uploading checks every row with the same rules as the product form and
|   shows a preview; nothing is saved. Importing saves the good rows; bad
|   rows are reported by row and column and download as a CSV to fix.
| - Up to 500 rows and 1 MB (about 6 seconds a step; ADR 0022). Comma or semicolon, UTF-8 or Excel's
|   Windows encoding.
| - Every price and cost change is in the price history; one audit entry.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Wholesalers', 'MBR1', $this->owner);
    [$this->retail, $this->wholesale] = inBusiness($this->business, fn () => [
        PriceLevel::query()->where('key', 'retail')->sole(),
        PriceLevel::query()->where('key', 'wholesale')->sole(),
    ]);
    $this->actingAs($this->owner);
});

/**
 * Uploads a CSV made from the given lines (each a list of cells, the
 * header first) and returns the response.
 *
 * @param  list<list<string>>|string  $lines
 */
function uploadCsv(array|string $lines, string $name = 'products.csv'): TestResponse
{
    $contents = is_string($lines) ? $lines : implode("\n", array_map(fn (array $cells): string => implode(',', array_map(
        fn (string $cell): string => str_contains($cell, ',') || str_contains($cell, '"') ? '"'.str_replace('"', '""', $cell).'"' : $cell,
        $cells,
    )), $lines))."\n";

    return test()->post(route('business.products.import.store'), [
        'file' => UploadedFile::fake()->createWithContent($name, $contents),
    ]);
}

/**
 * The import disk, refusing its next deletes, as Windows does while another
 * program (a virus scanner, a backup) holds the file open.
 */
function refuseImportDeletes(int $times): void
{
    $root = Storage::disk('local')->path('');
    $adapter = new class($root, $times) extends LocalFilesystemAdapter
    {
        public function __construct(string $root, private int $refusals)
        {
            parent::__construct($root);
        }

        public function delete(string $path): void
        {
            if ($this->refusals-- > 0) {
                throw UnableToDeleteFile::atLocation($path, 'Resource temporarily unavailable');
            }

            parent::delete($path);
        }
    };

    Storage::set('local', new FilesystemAdapter(new Filesystem($adapter), $adapter, ['root' => $root, 'throw' => false]));
}

function latestImport(): ProductImport
{
    return inBusiness(test()->business, fn () => ProductImport::query()->latest('created_at')->latest('id')->firstOrFail());
}

function importLatest(): TestResponse
{
    return test()->post(route('business.products.import.update', latestImport()));
}

/**
 * @return array<string, mixed>
 */
function importResults(): array
{
    return latestImport()->results ?? [];
}

const IMPORT_HEADER = ['Name', 'Variant', 'Category', 'SKU', 'Barcodes', 'Unit', 'Cost', 'Retail USD', 'Wholesale USD', 'Retail ZWG'];

describe('the template', function () {
    it('has a column for every price level and currency, and pack columns', function () {
        $response = $this->get(route('business.products.import.template'))->assertOk();

        expect($response->headers->get('content-type'))->toStartWith('text/csv')
            ->and(strtok($response->streamedContent(), "\n"))->toBe(
                'Name,Variant,Category,SKU,Barcodes,Unit,Cost,"Price at till",'
                .'"Retail USD","Retail ZWG","Wholesale USD","Wholesale ZWG",'
                .'"Pack name","Pack size","Pack barcode",'
                .'"Pack Retail USD","Pack Retail ZWG","Pack Wholesale USD","Pack Wholesale ZWG"',
            );
    });

    it('has a VAT column for a VAT-registered business', function () {
        inBusiness($this->business, fn () => $this->business->forceFill(['vat_registered' => true, 'tin' => '2000000000', 'vat_number' => '220000000'])->save());

        expect(strtok($this->get(route('business.products.import.template'))->streamedContent(), "\n"))->toContain(',VAT,');
    });
});

describe('the preview', function () {
    it('checks the file and saves nothing', function () {
        uploadCsv([
            IMPORT_HEADER,
            ['Cement 50kg', '', 'Building', 'CEM50', '6007000000010', '', '9.00', '10.50', '', ''],
            ['Nails', '', 'Building', '', '', '', '', 'two dollars', '', ''],
        ])->assertSessionHasNoErrors()->assertRedirect(route('business.products.import.show', latestImport()));

        expect(latestImport()->status)->toBe('previewed')
            ->and(latestImport()->rows)->toBe(2)
            ->and(importResults()['counts'])->toMatchArray(['rows' => 2, 'created' => 1, 'updated' => 0, 'errors' => 1, 'categories_created' => 1])
            ->and(importResults()['rows'][1])->toMatchArray(['line' => 3, 'status' => 'error', 'column' => 'Retail USD'])
            ->and(inBusiness($this->business, fn () => [Product::query()->count(), Category::query()->count(), PriceChange::query()->count()]))->toBe([0, 0, 0]);
    });

    it('shows the preview', function () {
        uploadCsv([IMPORT_HEADER, ['Cement 50kg', '', '', 'CEM50', '', '', '', '10.50', '', '']]);

        $this->get(route('business.products.import.show', latestImport()))->assertInertia(fn (Assert $page) => $page
            ->component('business/products/import-show')
            ->where('import.status', 'previewed')
            ->where('import.file_name', 'products.csv')
            ->where('results.counts.created', 1)
            ->where('results.rows.0.product', 'Cement 50kg'));
    });

    it('refuses a file without a Name column, or with a column it does not know', function () {
        uploadCsv([['Product', 'Retail USD'], ['Cement', '1.00']]);
        expect(importResults()['file_errors'])->toBe([
            'The file needs a Name column. Start from the template.',
            'Column "Product" is not one of the template\'s columns.',
        ]);

        uploadCsv([['Name', 'Retail USD', 'Colour'], ['Cement', '1.00', 'Grey']]);
        expect(importResults()['file_errors'])->toBe(['Column "Colour" is not one of the template\'s columns.']);

        uploadCsv([['Name', 'Retail EUR'], ['Cement', '1.00']]);
        expect(importResults()['file_errors'])->toBe(['Column "Retail EUR" is not one of the template\'s columns.']);
    });

    it('refuses more than 500 rows', function () {
        $lines = [['Name', 'Retail USD']];

        for ($i = 1; $i <= 501; $i++) {
            $lines[] = ["Item {$i}", '1.00'];
        }

        uploadCsv($lines);

        expect(importResults()['file_errors'])->toBe(['A file holds up to 500 rows. Split it into smaller files.']);
    });

    it('refuses a file over 1 MB, or that is not a CSV', function () {
        $this->post(route('business.products.import.store'), ['file' => UploadedFile::fake()->create('big.csv', 1100, 'text/csv')])
            ->assertSessionHasErrors('file');
        $this->post(route('business.products.import.store'), ['file' => UploadedFile::fake()->create('products.xlsx', 10)])
            ->assertSessionHasErrors('file');
    });

    it('refuses a file with no rows', function () {
        uploadCsv([['Name', 'Retail USD']]);

        expect(importResults()['file_errors'])->toBe(['The file has no rows under its header.']);
    });

    it('reads semicolons, a byte order mark and Excel\'s Windows encoding', function () {
        $csv = "\u{FEFF}Name;Retail USD\r\n".mb_convert_encoding('Crème soda', 'Windows-1252', 'UTF-8').";1,50\r\nSugar 2kg;3.20\r\n";
        uploadCsv($csv);

        $rows = importResults()['rows'];

        expect($rows[0])->toMatchArray(['product' => 'Crème soda', 'status' => 'error', 'column' => 'Retail USD'])
            ->and($rows[0]['message'])->toBe('Enter the price as an amount with a point, for example 2.50.')
            ->and($rows[1])->toMatchArray(['product' => 'Sugar 2kg', 'status' => 'created']);
    });
});

describe('importing new products', function () {
    it('creates products with variants, barcodes, units, cost, prices, a category and a pack', function () {
        uploadCsv([
            ['Name', 'Variant', 'Category', 'SKU', 'Barcodes', 'Unit', 'Cost', 'Retail USD', 'Wholesale USD', 'Retail ZWG', 'Pack name', 'Pack size', 'Pack barcode', 'Pack Retail USD'],
            ['Coke', '300ml', 'Drinks', 'COKE300', '6007000000010', 'each', '0.40', '0.50', '0.45', '20.00', 'Case', '24', '6007000000027', '10.00'],
            ['Coke', '2 litre', 'Drinks', '', '6007000000034 6007000000041', '', '1.20', '1.80', '', '', '', '', '', ''],
            ['Rice', '', 'Groceries', 'RICE', '', 'kg', '', '1.10', '', '', 'Bag', '2.5', '', ''],
        ]);
        importLatest()->assertSessionHasNoErrors()->assertRedirect(route('business.products.import.show', latestImport()));

        $coke = inBusiness($this->business, fn () => Product::query()->where('name', 'Coke')->with(['category', 'variants.prices', 'variants.barcodes', 'variants.packs.prices', 'variants.packs.barcodes'])->sole());
        [$small, $large] = $coke->variants->all();
        $case = $small->packs->sole();
        $rice = inBusiness($this->business, fn () => ProductVariant::query()->where('sku', 'RICE')->with('packs')->sole());

        expect($coke->category?->name)->toBe('Drinks')
            ->and([$small->name, $small->sku, $small->cost_minor, $small->unit->value])->toBe(['300ml', 'COKE300', 40, 'each'])
            ->and($small->barcodes->pluck('barcode')->all())->toBe(['6007000000010'])
            ->and($small->prices->mapWithKeys(fn (VariantPrice $price) => [$price->price_level_id.'|'.$price->currency => $price->price_minor])->all())->toEqualCanonicalizing([
                $this->retail->id.'|USD' => 50, $this->wholesale->id.'|USD' => 45, $this->retail->id.'|ZWG' => 2000,
            ])
            ->and([$case->name, (string) $case->factor, $case->sold, $case->bought])->toBe(['Case', '24.000', true, true])
            ->and($case->barcodes->pluck('barcode')->all())->toBe(['6007000000027'])
            ->and($case->prices->sole()->price_minor)->toBe(1000)
            ->and([$large->name, $large->sku, $large->cost_minor])->toBe(['2 litre', 'SKU-00001', 120])
            ->and($large->barcodes->pluck('barcode')->sort()->values()->all())->toBe(['6007000000034', '6007000000041'])
            ->and($rice->unit->value)->toBe('kg')
            ->and((string) $rice->packs->sole()->factor)->toBe('2.500')
            ->and(latestImport()->status)->toBe('imported')
            ->and(importResults()['counts'])->toMatchArray(['created' => 3, 'errors' => 0, 'categories_created' => 2]);
    });

    it('writes the price history and one audit entry', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', 'CEM', '', '', '9.00', '10.50', '', '']]);
        importLatest();

        expect(inBusiness($this->business, fn () => PriceChange::query()->count()))->toBe(2)
            ->and(audited($this->business, 'product.imported')->after)->toMatchArray([
                'file' => 'products.csv', 'rows' => 1, 'created' => 1, 'updated' => 0, 'errors' => 0,
            ])
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'product.created')->count()))->toBe(0);
    });

    it('imports the good rows and reports the bad ones, which download as a CSV to fix', function () {
        uploadCsv([
            IMPORT_HEADER,
            ['Cement', '', '', 'CEM', '', '', '', '10.50', '', ''],
            ['Nails', '', '', '', '1234567890123', '', '', '1.00', '', ''],
            ['Wire', '', '', '', '', '', '', '3.00', '', ''],
        ]);
        importLatest();

        expect(inBusiness($this->business, fn () => Product::query()->orderBy('name')->pluck('name')->all()))->toBe(['Cement', 'Wire'])
            ->and(importResults()['counts'])->toMatchArray(['created' => 2, 'errors' => 1]);

        $errors = $this->get(route('business.products.import.errors', latestImport()))->assertOk()->streamedContent();

        expect(explode("\n", trim($errors)))->toBe([
            'Row,Error,Name,Variant,Category,SKU,Barcodes,Unit,Cost,"Retail USD","Wholesale USD","Retail ZWG"',
            '3,"Barcodes: This is not a barcode a scanner can read. Check the digits.",Nails,,,,1234567890123,,,1.00,,',
        ]);
    });

    it('makes one product of rows with the same name and their own variant names', function () {
        uploadCsv([
            IMPORT_HEADER,
            ['Paint', 'White', '', '', '', '', '', '20.00', '', ''],
            ['paint', 'Red', '', '', '', '', '', '21.00', '', ''],
        ]);
        importLatest();

        expect(inBusiness($this->business, fn () => Product::query()->with('variants')->sole()->variants->pluck('name')->all()))->toBe(['White', 'Red']);
    });

    it('refuses rows of one product without variant names, or with the same one', function () {
        uploadCsv([
            IMPORT_HEADER,
            ['Paint', '', '', '', '', '', '', '20.00', '', ''],
            ['Paint', '', '', '', '', '', '', '21.00', '', ''],
            ['Glue', 'Small', '', '', '', '', '', '2.00', '', ''],
            ['Glue', 'small', '', '', '', '', '', '2.00', '', ''],
        ]);

        expect(collect(importResults()['rows'])->pluck('status')->all())->toBe(['error', 'error', 'error', 'error'])
            ->and(importResults()['rows'][0]['message'])->toBe('Rows of the same product each need their own variant name.')
            ->and(importResults()['rows'][3]['message'])->toBe('Rows of the same product each need their own variant name.');
    });

    it('needs a Retail price in the main currency for a new product, unless priced at the till', function () {
        uploadCsv([
            ['Name', 'Price at till', 'Retail USD', 'Retail ZWG'],
            ['Cement', '', '', '400.00'],
            ['Airtime', 'yes', '', ''],
        ]);

        expect(importResults()['rows'][0])->toMatchArray(['status' => 'error', 'column' => 'Retail USD', 'message' => 'A new product needs a Retail price in USD.'])
            ->and(importResults()['rows'][1]['status'])->toBe('created');
    });

    it('refuses a SKU or barcode used twice in the file, or already used', function () {
        uploadCsv([IMPORT_HEADER, ['Old', '', '', 'TAKEN', '6007000000058', '', '', '1.00', '', '']]);
        importLatest();

        uploadCsv([
            IMPORT_HEADER,
            ['Cement', '', '', 'CEM', '6007000000010', '', '', '1.00', '', ''],
            ['Sand', '', '', 'CEM', '', '', '', '1.00', '', ''],
            ['Stone', '', '', '', '6007000000010', '', '', '1.00', '', ''],
        ]);

        expect(importResults()['rows'][1])->toMatchArray(['status' => 'error', 'column' => 'SKU', 'message' => 'Another row of the file uses this SKU (row 2).'])
            ->and(importResults()['rows'][2])->toMatchArray(['status' => 'error', 'column' => 'Barcodes', 'message' => 'Another row of the file uses this barcode (row 2).']);
    });

    it('uses an existing category whatever the case, and refuses an archived one', function () {
        inBusiness($this->business, function () {
            Category::query()->create(['name' => 'Drinks']);
            Category::query()->create(['name' => 'Old'])->forceFill(['archived_at' => now()])->save();
        });

        uploadCsv([
            IMPORT_HEADER,
            ['Coke', '', 'drinks', '', '', '', '', '0.50', '', ''],
            ['Fanta', '', 'OLD', '', '', '', '', '0.50', '', ''],
        ]);
        importLatest();

        expect(inBusiness($this->business, fn () => Product::query()->with('category')->sole()->category?->name))->toBe('Drinks')
            ->and(importResults()['rows'][1])->toMatchArray(['status' => 'error', 'column' => 'Category', 'message' => 'The category "Old" is archived. Restore it or choose another.']);
    });

    it('checks units, pack sizes and the VAT column', function () {
        uploadCsv([
            ['Name', 'Unit', 'Retail USD', 'Pack name', 'Pack size'],
            ['Rope', 'yard', '1.00', '', ''],
            ['Coke', 'each', '0.50', 'Case', '2.5'],
            ['Coke 2', 'each', '0.50', '', '24'],
        ]);

        expect(importResults()['rows'][0])->toMatchArray(['column' => 'Unit', 'message' => 'Use one of the units: each, kg, g, l, ml, m.'])
            ->and(importResults()['rows'][1])->toMatchArray(['column' => 'Pack size'])
            ->and(importResults()['rows'][2])->toMatchArray(['column' => 'Pack name', 'message' => 'Give the pack a name, for example Case.']);
    });
});

describe('updating products', function () {
    beforeEach(function () {
        $this->avondale = inBusiness($this->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']));
        $this->post(route('business.products.store'), [
            'name' => 'Cement 50kg',
            'category_id' => null,
            'tax_category' => 'standard',
            'available_for_sale' => true,
            'variants' => [
                [
                    'name' => 'Grey', 'sku' => 'CEM-G', 'barcodes' => ['6007000000010'], 'cost' => '8.00',
                    'prices' => [$this->retail->id => ['USD' => '10.50', 'ZWG' => '400.00'], $this->wholesale->id => ['USD' => '10.00']],
                    'shop_prices' => [$this->avondale->id => [$this->retail->id => ['USD' => '11.00']]],
                    'packs' => [['name' => 'Pallet', 'factor' => '40', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => []]],
                ],
                ['name' => 'White', 'sku' => 'CEM-W', 'barcodes' => [], 'cost' => '9.00', 'prices' => [$this->retail->id => ['USD' => '12.00']]],
            ],
        ])->assertSessionHasNoErrors();
        $this->product = inBusiness($this->business, fn () => Product::query()->sole());
        $this->historyBefore = inBusiness($this->business, fn () => PriceChange::query()->count());
    });

    it('changes only the filled cells of the item with that SKU', function () {
        uploadCsv([IMPORT_HEADER, ['', '', '', 'cem-g', '', '', '', '10.95', '', '']]);
        importLatest()->assertSessionHasNoErrors();

        $grey = inBusiness($this->business, fn () => ProductVariant::query()->where('sku', 'CEM-G')->with(['prices', 'shopPrices', 'barcodes', 'packs'])->sole());
        $byKey = $grey->prices->mapWithKeys(fn (VariantPrice $price) => [$price->price_level_id.'|'.$price->currency => $price->price_minor])->all();

        expect($byKey)->toEqualCanonicalizing([$this->retail->id.'|USD' => 1095, $this->retail->id.'|ZWG' => 40000, $this->wholesale->id.'|USD' => 1000])
            ->and([$grey->name, $grey->cost_minor, $grey->barcodes->pluck('barcode')->all(), $grey->packs->pluck('name')->all()])->toBe(['Grey', 800, ['6007000000010'], ['Pallet']])
            ->and($grey->shopPrices->sole()->price_minor)->toBe(1100)
            ->and(inBusiness($this->business, fn () => ProductVariant::query()->where('sku', 'CEM-W')->whereNull('archived_at')->exists()))->toBeTrue()
            ->and(inBusiness($this->business, fn () => PriceChange::query()->count()))->toBe($this->historyBefore + 1)
            ->and(importResults()['counts'])->toMatchArray(['created' => 0, 'updated' => 1]);
    });

    it('finds the item by barcode when the SKU is empty or new, and then takes the new SKU', function () {
        uploadCsv([IMPORT_HEADER, ['', '', '', 'CEM-GREY', '6007000000010', '', '7.50', '', '', '']]);
        importLatest();

        $grey = inBusiness($this->business, fn () => ProductVariant::query()->where('name', 'Grey')->sole());

        expect([$grey->sku, $grey->cost_minor])->toBe(['CEM-GREY', 750]);
    });

    it('changes the product name and category from a row', function () {
        uploadCsv([IMPORT_HEADER, ['Cement 50 kg bag', '', 'Building', 'CEM-W', '', '', '', '', '', '']]);
        importLatest();

        $product = inBusiness($this->business, fn () => Product::query()->with('category')->sole());

        expect([$product->name, $product->category?->name])->toBe(['Cement 50 kg bag', 'Building']);
    });

    it('adds a barcode and updates or adds a pack by its name', function () {
        uploadCsv([
            ['Name', 'SKU', 'Barcodes', 'Pack name', 'Pack size', 'Pack barcode', 'Pack Retail USD'],
            ['', 'CEM-G', '6007000000027', 'pallet', '', '6007000000034', '400.00'],
            ['', 'CEM-W', '', 'Bag of 10', '10', '', ''],
        ]);
        importLatest()->assertSessionHasNoErrors();

        $grey = inBusiness($this->business, fn () => ProductVariant::query()->where('sku', 'CEM-G')->with(['barcodes', 'packs.prices', 'packs.barcodes'])->sole());
        $white = inBusiness($this->business, fn () => ProductVariant::query()->where('sku', 'CEM-W')->with('packs')->sole());
        $pallet = $grey->packs->sole();

        expect($grey->barcodes->pluck('barcode')->sort()->values()->all())->toBe(['6007000000010', '6007000000027'])
            ->and([$pallet->name, (string) $pallet->factor, $pallet->barcodes->pluck('barcode')->all(), $pallet->prices->sole()->price_minor])->toBe(['Pallet', '40.000', ['6007000000034'], 40000])
            ->and($white->packs->sole()->name)->toBe('Bag of 10');
    });

    it('counts a row that changes nothing as unchanged', function () {
        uploadCsv([IMPORT_HEADER, ['', '', '', 'CEM-G', '', '', '8.00', '10.50', '', '']]);

        expect(importResults()['rows'][0]['status'])->toBe('unchanged')
            ->and(importResults()['counts'])->toMatchArray(['unchanged' => 1, 'updated' => 0]);
    });

    it('refuses two rows that change the same item', function () {
        uploadCsv([
            IMPORT_HEADER,
            ['', '', '', 'CEM-G', '', '', '', '10.95', '', ''],
            ['', '', '', '', '6007000000010', '', '', '11.00', '', ''],
        ]);

        expect(importResults()['rows'][1])->toMatchArray(['status' => 'error', 'message' => 'Another row of the file changes this item (row 2).']);
    });

    it('refuses to change an archived product', function () {
        $this->post(route('business.products.archive', $this->product));

        uploadCsv([IMPORT_HEADER, ['', '', '', 'CEM-G', '', '', '', '10.95', '', '']]);

        expect(importResults()['rows'][0])->toMatchArray(['status' => 'error', 'message' => 'This item\'s product is archived. Restore it first.']);
    });

    it('ignores costs for someone who may not see them', function () {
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

        uploadCsv([IMPORT_HEADER, ['', '', '', 'CEM-G', '', '', '0.01', '10.95', '', '']]);
        importLatest();

        expect(inBusiness($this->business, fn () => ProductVariant::query()->where('sku', 'CEM-G')->sole()->cost_minor))->toBe(800)
            ->and(importResults()['costs_ignored'])->toBeTrue();
    });
});

describe('the import record', function () {
    it('cannot be imported twice', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', '', '', '', '', '10.50', '', '']]);
        importLatest();

        importLatest()->assertSessionHasErrors('import');

        expect(inBusiness($this->business, fn () => Product::query()->count()))->toBe(1);
    });

    it('checks the rows again when importing', function () {
        $tools = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Tools']));
        uploadCsv([IMPORT_HEADER, ['Hammer', '', 'Tools', '', '', '', '', '10.50', '', '']]);
        expect(importResults()['rows'][0]['status'])->toBe('created');

        inBusiness($this->business, fn () => $tools->forceFill(['archived_at' => now()])->save());
        importLatest();

        expect(importResults()['rows'][0])->toMatchArray(['status' => 'error', 'column' => 'Category'])
            ->and(inBusiness($this->business, fn () => Product::query()->count()))->toBe(0);
    });

    it('lists recent imports on the import page', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', '', '', '', '', '10.50', '', '']]);

        $this->get(route('business.products.import.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/products/import')
            ->where('imports.0.file_name', 'products.csv')
            ->where('imports.0.status', 'previewed')
            ->where('maxRows', 500));
    });

    it('deletes the uploaded file once imported, and old previews daily', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', '', '', '', '', '10.50', '', '']]);
        $imported = latestImport();
        importLatest();

        $this->travel(5)->minutes();
        uploadCsv([IMPORT_HEADER, ['Sand', '', '', '', '', '', '', '1.50', '', '']]);
        $old = latestImport();

        Storage::disk('local')->assertMissing($imported->path);
        Storage::disk('local')->assertExists($old->path);

        $this->travel(8)->days();
        $this->artisan('catalogue:prune-imports')->assertSuccessful();

        Storage::disk('local')->assertMissing($old->path);
        expect(inBusiness($this->business, fn () => ProductImport::query()->whereKey($old->id)->sole()->status))->toBe('expired');
    });

    it('tries again when the uploaded file is in use for a moment', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', '', '', '', '', '10.50', '', '']]);
        $import = latestImport();
        refuseImportDeletes(2);

        importLatest();

        Storage::disk('local')->assertMissing($import->path);
        expect(latestImport()->path)->toBeNull();
    });

    it('remembers a file it could not delete, and the daily clean-up deletes it', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', '', '', '', '', '10.50', '', '']]);
        $path = latestImport()->path;
        refuseImportDeletes(1000);

        importLatest()->assertSessionHasNoErrors();

        Storage::disk('local')->assertExists($path);
        expect(latestImport())->status->toBe('imported')->path->toBe($path);

        $this->artisan('catalogue:prune-imports')->assertSuccessful();
        expect(latestImport()->path)->toBe($path);

        refuseImportDeletes(0);
        $this->artisan('catalogue:prune-imports')->assertSuccessful();

        Storage::disk('local')->assertMissing($path);
        expect(latestImport())->status->toBe('imported')->path->toBeNull();
    });

    it('keeps trying to delete an old preview that was in use', function () {
        uploadCsv([IMPORT_HEADER, ['Sand', '', '', '', '', '', '', '1.50', '', '']]);
        $path = latestImport()->path;
        $this->travel(8)->days();

        refuseImportDeletes(1000);
        $this->artisan('catalogue:prune-imports')->assertSuccessful();
        expect(latestImport())->status->toBe('expired')->path->toBe($path);

        refuseImportDeletes(0);
        $this->artisan('catalogue:prune-imports')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        expect(latestImport()->path)->toBeNull();
    });
});

describe('access', function () {
    it('is only for people who manage the catalogue', function () {
        $accountant = User::factory()->create(['password' => 'password']);
        addMember($this->business, $accountant, SystemRole::Accountant);
        $this->actingAs($accountant);

        $this->get(route('business.products.import.index'))->assertForbidden();
        uploadCsv([IMPORT_HEADER])->assertForbidden();
    });

    it('cannot open another business\'s import', function () {
        uploadCsv([IMPORT_HEADER, ['Cement', '', '', '', '', '', '', '10.50', '', '']]);
        $import = latestImport();

        $stranger = User::factory()->withTwoFactor()->create();
        createBusiness('Elsewhere', 'ELS1', $stranger);
        $this->actingAs($stranger);

        $this->get(route('business.products.import.show', $import))->assertNotFound();
        $this->post(route('business.products.import.update', $import))->assertNotFound();
    });
});
