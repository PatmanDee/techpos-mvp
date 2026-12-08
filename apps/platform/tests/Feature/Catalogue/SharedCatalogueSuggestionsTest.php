<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Catalogue\Shared\Models\BarcodeSuggestion;
use App\Domain\Catalogue\Shared\Models\SharedProduct;
use App\Domain\Catalogue\Shared\SharedProductSource;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use App\Domain\Identity\SystemRole;
use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| MIG-01, ADR 0023: every manufacturer's GS1 barcode a business saves on the
| product form or in a CSV import becomes that business's suggestion for
| the shared catalogue: the barcode, the product and variant name, and the
| category name. Never prices, stock or anything else.
|
| - One suggestion per business and barcode; the latest save wins.
| - Published automatically once 3 different businesses agree on the name
|   (compared by key), unless an operator already has an entry for it.
| - A business sees only its own suggestions; operators see every one. The
|   agreement is counted in the database, which never hands the business
|   the other businesses' ids.
| - An owner may stop suggesting; their suggestions are then removed.
*/

beforeEach(function () {
    $this->sharedOwners = [];
    $this->sharedBusinesses = [];

    foreach (['Mbare Hardware', 'Avondale Grocer', 'Bulawayo Spar', 'Mutare Mart'] as $i => $name) {
        $owner = User::factory()->withTwoFactor()->create();
        $this->sharedOwners[$i] = $owner;
        $this->sharedBusinesses[$i] = createBusiness($name, 'SHP'.$i, $owner);
    }
});

/**
 * Saves a new product on the product form as business $i's owner.
 *
 * @param  list<string>  $barcodes
 * @param  list<array<string, mixed>>  $packs
 */
function shareSave(int $i, string $name, array $barcodes, ?string $category = null, string $variant = '', array $packs = []): void
{
    $business = test()->sharedBusinesses[$i];
    [$retailId, $categoryId] = inBusiness($business, fn () => [
        PriceLevel::query()->where('key', 'retail')->sole()->id,
        $category === null ? null : Category::query()->firstOrCreate(['name' => $category])->id,
    ]);

    test()->flushSession();
    test()->actingAs(test()->sharedOwners[$i])->post(route('business.products.store'), [
        'name' => $name,
        'category_id' => $categoryId,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [['name' => $variant, 'sku' => '', 'barcodes' => $barcodes, 'cost' => '', 'prices' => [$retailId => ['USD' => '1.00']], 'packs' => $packs]],
    ])->assertSessionHasNoErrors();
}

/**
 * Every suggestion, read as an operator.
 *
 * @return list<array{business: string, barcode: string, name: string, key: string, category: string|null}>
 */
function allSuggestions(): array
{
    $context = app(TenantContext::class);
    $context->forget();
    $context->setPlatformOperator(true);

    // Not through the model: its business scope matches nothing without a
    // business. Row-level security lets the operator read every row.
    try {
        return array_map(fn (object $s): array => [
            'business' => $s->business,
            'barcode' => $s->barcode,
            'name' => $s->name,
            'key' => $s->name_key,
            'category' => $s->category_name,
        ], DB::select(<<<'SQL'
            select b.name as business, s.barcode, s.name, s.name_key, s.category_name
            from catalogue_suggestions s join businesses b on b.id = s.business_id
            order by s.created_at, s.id
        SQL));
    } finally {
        $context->forget();
    }
}

function sharingOf(Business $business): bool
{
    return inBusiness($business, fn () => $business->fresh()?->shares_barcodes);
}

describe('suggesting', function () {
    it('suggests the barcode, name and category of a product saved on the form', function () {
        shareSave(0, 'Mazoe Orange Crush', ['6001234567899'], 'Drinks', variant: '2L');

        expect(allSuggestions())->toBe([[
            'business' => 'Mbare Hardware',
            'barcode' => '6001234567899',
            'name' => 'Mazoe Orange Crush 2L',
            'key' => 'mazoe orange crush 2l',
            'category' => 'Drinks',
        ]]);
    });

    it('never suggests a shop\'s own code, a restricted GS1 number or a pack barcode', function () {
        shareSave(0, 'Loose sugar', ['SUGAR-1', '2001234567893'], packs: [[
            'name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => ['16001234567896'], 'prices' => [],
        ]]);

        expect(allSuggestions())->toBe([]);
    });

    it('keeps one suggestion per business and barcode, the latest save winning', function () {
        shareSave(0, 'Coke', ['6001234567899']);
        $product = inBusiness($this->sharedBusinesses[0], fn () => Product::query()->with('variants.barcodes')->sole());
        $retailId = inBusiness($this->sharedBusinesses[0], fn () => PriceLevel::query()->where('key', 'retail')->sole()->id);

        $this->put(route('business.products.update', $product), [
            'name' => 'Coca-Cola 2L',
            'category_id' => null,
            'description' => '',
            'tax_category' => 'standard',
            'available_for_sale' => true,
            'variants' => [['id' => $product->variants->sole()->id, 'name' => '', 'sku' => $product->variants->sole()->sku, 'barcodes' => ['6001234567899'], 'cost' => '', 'prices' => [$retailId => ['USD' => '1.00']]]],
        ])->assertSessionHasNoErrors();

        expect(array_column(allSuggestions(), 'name'))->toBe(['Coca-Cola 2L']);
    });

    it('suggests from a CSV import too', function () {
        Storage::fake('local');
        $this->flushSession();
        $this->actingAs($this->sharedOwners[1])->post(route('business.products.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', "Name,Barcodes,Retail USD\nLacto 500ml,6009876543219,1.20\n"),
        ])->assertSessionHasNoErrors();

        expect(allSuggestions())->toBe([]);

        $import = inBusiness($this->sharedBusinesses[1], fn () => ProductImport::query()->sole());
        $this->post(route('business.products.import.update', $import))->assertSessionHasNoErrors();

        expect(allSuggestions())->toBe([[
            'business' => 'Avondale Grocer',
            'barcode' => '6009876543219',
            'name' => 'Lacto 500ml',
            'key' => 'lacto 500ml',
            'category' => null,
        ]]);
    });
});

describe('publishing when businesses agree', function () {
    it('publishes once 3 businesses agree on the name, and audits it without naming them', function () {
        shareSave(0, 'Coca-Cola 2L', ['6001234567899'], 'Drinks');
        shareSave(1, 'COCA COLA 2 L', ['6001234567899'], 'Cold drinks');

        expect(SharedProduct::query()->count())->toBe(0);

        shareSave(2, 'coca cola (2l)', ['6001234567899'], 'Cold drinks');

        $entry = SharedProduct::query()->sole();
        expect($entry)
            ->barcode->toBe('6001234567899')
            ->name->toBe('coca cola (2l)')
            ->brand->toBeNull()
            ->size->toBeNull()
            ->category_name->toBe('Cold drinks')
            ->status->toBe(SharedProductStatus::Published)
            ->source->toBe(SharedProductSource::Agreement)
            ->reviewed_by_user_id->toBeNull();

        $audit = PlatformAuditEntry::query()->where('action', 'catalogue.agreed')->sole();
        expect($audit->business_id)->toBeNull()
            ->and($audit->operator_user_id)->toBeNull()
            ->and($audit->after)->toEqual(['barcode' => '6001234567899', 'name' => 'coca cola (2l)', 'businesses' => 3]);
    });

    it('waits while names differ, and publishes when a third agrees', function () {
        shareSave(0, 'Coca-Cola 2L', ['6001234567899']);
        shareSave(1, 'Coke 2 litre', ['6001234567899']);
        shareSave(2, 'Coca Cola 2L', ['6001234567899']);

        expect(SharedProduct::query()->count())->toBe(0);

        shareSave(3, 'coca-cola 2l', ['6001234567899']);

        expect(SharedProduct::query()->sole()->name)->toBe('coca-cola 2l');
    });

    it('never replaces an operator\'s entry, published or rejected', function (SharedProductStatus $status) {
        SharedProduct::query()->create([
            'barcode' => '6001234567899', 'name' => 'Coca-Cola', 'brand' => 'Coca-Cola', 'size' => '2 L',
            'status' => $status, 'source' => SharedProductSource::Operator,
        ]);

        foreach ([0, 1, 2] as $i) {
            shareSave($i, 'Coke 2L', ['6001234567899']);
        }

        expect(SharedProduct::query()->sole())
            ->name->toBe('Coca-Cola')
            ->status->toBe($status)
            ->and(PlatformAuditEntry::query()->where('action', 'catalogue.agreed')->count())->toBe(0);
    })->with([SharedProductStatus::Published, SharedProductStatus::Rejected]);

    it('reads the catalogue without a business, like the VAT rates', function () {
        SharedProduct::query()->create(['barcode' => '6001234567899', 'name' => 'Coke', 'status' => SharedProductStatus::Published, 'source' => SharedProductSource::Operator]);
        app(TenantContext::class)->forget();

        expect(SharedProduct::query()->count())->toBe(1);
    });

    it('refuses a barcode that is not a GS1 number', function () {
        expect(fn () => DB::transaction(fn () => SharedProduct::query()->create([
            'barcode' => 'SHOP-1', 'name' => 'Coke', 'status' => SharedProductStatus::Published, 'source' => SharedProductSource::Operator,
        ])))->toThrow(QueryException::class);
    });
});

describe('keeping suggestions to their business', function () {
    beforeEach(function () {
        shareSave(0, 'Coke', ['6001234567899']);
        shareSave(1, 'Coke', ['6001234567899']);
        app(TenantContext::class)->forget();
    });

    it('shows a business only its own suggestions, through Eloquent or raw SQL', function () {
        inBusiness($this->sharedBusinesses[0]);

        expect(BarcodeSuggestion::query()->count())->toBe(1)
            ->and(DB::select('select business_id from catalogue_suggestions'))->toHaveCount(1)
            ->and(DB::select('select business_id from catalogue_suggestions')[0]->business_id)->toBe($this->sharedBusinesses[0]->id);
    });

    it('refuses a suggestion written for another business', function () {
        inBusiness($this->sharedBusinesses[0]);

        expect(fn () => DB::transaction(fn () => DB::insert(
            "insert into catalogue_suggestions (id, business_id, barcode, name, name_key, created_at, updated_at) values (gen_random_uuid(), ?, '6009876543219', 'Planted', 'planted', now(), now())",
            [$this->sharedBusinesses[1]->id],
        )))->toThrow(QueryException::class, 'row-level security');
    });

    it('shows nothing without a business, and everything to an operator', function () {
        expect(DB::select('select id from catalogue_suggestions'))->toBe([])
            ->and(allSuggestions())->toHaveCount(2);
    });

    it('counts agreement in the database without showing a business who else agreed', function () {
        inBusiness($this->sharedBusinesses[0]);

        // The function returns only a published name and a count.
        $rows = DB::select('select * from catalogue_publish_agreed(?, ?, ?)', [(string) Str::uuid7(), '6001234567899', 2]);

        expect($rows)->toHaveCount(1)
            ->and((array) $rows[0])->toBe(['published_name' => 'Coke', 'businesses' => 2])
            ->and(DB::select('select id from catalogue_suggestions'))->toHaveCount(1);
    });
});

describe('opting out', function () {
    it('lets the owner stop suggesting, removing what the business suggested, and audits it', function () {
        shareSave(0, 'Coke', ['6001234567899']);

        $this->put(route('business.details.barcode-sharing'), ['shares_barcodes' => false])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.details.edit'));

        expect(sharingOf($this->sharedBusinesses[0]))->toBeFalse()
            ->and(allSuggestions())->toBe([])
            ->and(audited($this->sharedBusinesses[0], 'business.barcode_sharing')->after)->toEqual(['shares_barcodes' => false, 'suggestions_removed' => 1]);

        shareSave(0, 'Fanta', ['6009876543219']);

        expect(allSuggestions())->toBe([]);

        $this->put(route('business.details.barcode-sharing'), ['shares_barcodes' => true])->assertSessionHasNoErrors();
        shareSave(0, 'Sprite', ['6001112223336']);

        expect(array_column(allSuggestions(), 'name'))->toBe(['Sprite']);
    });

    it('is the owner\'s choice only', function () {
        $manager = User::factory()->create();
        addMember($this->sharedBusinesses[0], $manager, SystemRole::Manager);

        $this->actingAs($manager)->put(route('business.details.barcode-sharing'), ['shares_barcodes' => false])->assertForbidden();

        expect(sharingOf($this->sharedBusinesses[0]))->toBeTrue();
    });

    it('shows the setting on the business details page', function () {
        $this->actingAs($this->sharedOwners[0])->get(route('business.details.edit'))
            ->assertInertia(fn ($page) => $page->where('business.shares_barcodes', true));
    });
});
