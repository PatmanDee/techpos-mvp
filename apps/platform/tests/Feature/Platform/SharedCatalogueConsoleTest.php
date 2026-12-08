<?php

use App\Domain\Catalogue\Shared\Models\BarcodeSuggestion;
use App\Domain\Catalogue\Shared\Models\SharedProduct;
use App\Domain\Catalogue\Shared\SharedName;
use App\Domain\Catalogue\Shared\SharedProductSource;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Domain\Tenancy\Models\Business;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| MIG-01, ADR 0023 (spec 5.1, shared catalogue moderation): operators load
| the first entries from a CSV, see what businesses suggest and who
| suggested it, and publish, edit or reject any entry. Every change is in
| the operators' audit log.
*/

beforeEach(function () {
    $this->operator = operator();
    $this->operator->save();
    $this->actingAs($this->operator);
});

/**
 * Records a business's suggestion directly, as SaveProduct would.
 */
function suggestFor(Business $business, string $barcode, string $name, ?string $category = null): void
{
    inBusiness($business, fn () => BarcodeSuggestion::query()->create([
        'barcode' => $barcode, 'name' => $name, 'name_key' => SharedName::key($name), 'category_name' => $category,
    ]));
}

function sharedEntry(string $barcode, string $name, SharedProductStatus $status = SharedProductStatus::Published): SharedProduct
{
    return SharedProduct::query()->create(['barcode' => $barcode, 'name' => $name, 'status' => $status, 'source' => SharedProductSource::Operator]);
}

/**
 * @param  list<string>  $lines
 */
function uploadSharedCsv(array $lines): TestResponse
{
    return test()->post(route('admin.catalogue.import'), [
        'file' => UploadedFile::fake()->createWithContent('catalogue.csv', implode("\n", $lines)."\n"),
    ]);
}

it('is hidden from anyone who is not an operator', function () {
    $this->actingAs(User::factory()->withTwoFactor()->create());

    $this->get(route('admin.catalogue.index'))->assertNotFound();
    $this->get(route('admin.catalogue.suggestions'))->assertNotFound();
});

describe('the catalogue page', function () {
    it('lists entries with how many businesses suggested each, searched and filtered', function () {
        sharedEntry('6001234567899', 'Coca-Cola 2L');
        sharedEntry('6009876543219', 'Fanta 2L', SharedProductStatus::Rejected);
        suggestFor(createBusiness('A', 'AAA1'), '6001234567899', 'Coke');

        $this->get(route('admin.catalogue.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/catalogue/index')
                ->has('entries', 2)
                ->where('entries.0', [
                    'barcode' => '6001234567899', 'name' => 'Coca-Cola 2L', 'brand' => null, 'size' => null,
                    'category_name' => null, 'status' => 'published', 'source' => 'operator', 'businesses' => 1,
                ])
                ->where('pagination.total', 2)
                ->where('suggestionsWaiting', 0));

        $this->get(route('admin.catalogue.index', ['q' => 'fanta']))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.barcode', '6009876543219'));
        $this->get(route('admin.catalogue.index', ['q' => '600123']))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.barcode', '6001234567899'));
        $this->get(route('admin.catalogue.index', ['status' => 'rejected']))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('filters.status', 'rejected'));
    });
});

describe('suggestions', function () {
    it('lists barcodes without an entry, most suggested first, with their names', function () {
        [$a, $b, $c] = [createBusiness('A', 'AAA1'), createBusiness('B', 'BBB1'), createBusiness('C', 'CCC1')];
        suggestFor($a, '6001234567899', 'Coke 2L');
        suggestFor($b, '6001234567899', 'COKE 2 L');
        suggestFor($c, '6001234567899', 'Coca-Cola');
        suggestFor($a, '6009876543219', 'Fanta');
        suggestFor($b, '6001112223336', 'Sprite');
        sharedEntry('6001112223336', 'Sprite');

        $this->get(route('admin.catalogue.suggestions'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/catalogue/suggestions')
                ->has('suggestions', 2)
                ->where('suggestions.0.barcode', '6001234567899')
                ->where('suggestions.0.businesses', 3)
                ->where('suggestions.0.names', [
                    ['name' => 'COKE 2 L', 'businesses' => 2],
                    ['name' => 'Coca-Cola', 'businesses' => 1],
                ])
                ->where('suggestions.1.barcode', '6009876543219'));
    });

    it('shows a barcode\'s entry and who suggested what', function () {
        $a = createBusiness('Mbare Grocer', 'AAA1');
        suggestFor($a, '6001234567899', 'Coke 2L', 'Drinks');

        $this->get(route('admin.catalogue.show', '6001234567899'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/catalogue/show')
                ->where('barcode', '6001234567899')
                ->where('entry', null)
                ->where('suggestions.0.business', ['id' => $a->id, 'name' => 'Mbare Grocer'])
                ->where('suggestions.0.name', 'Coke 2L')
                ->where('suggestions.0.category_name', 'Drinks'));
    });

    it('does not open a code that is not shared', function (string $barcode) {
        $this->get(route('admin.catalogue.show', $barcode))->assertNotFound();
    })->with(['2001234567893', '6001234567890']);
});

describe('reviewing', function () {
    it('publishes an entry with its name, brand, size and category, and audits it', function () {
        $this->put(route('admin.catalogue.update', '6001234567899'), [
            'name' => 'Orange Crush', 'brand' => 'Mazoe', 'size' => '2L', 'category_name' => 'Cold drinks',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.catalogue.show', '6001234567899'));

        expect(SharedProduct::query()->sole())
            ->name->toBe('Orange Crush')
            ->brand->toBe('Mazoe')
            ->size->toBe('2L')
            ->category_name->toBe('Cold drinks')
            ->status->toBe(SharedProductStatus::Published)
            ->source->toBe(SharedProductSource::Operator)
            ->reviewed_by_user_id->toBe($this->operator->id)
            ->and(PlatformAuditEntry::query()->where('action', 'catalogue.published')->sole()->after)->toEqual([
                'barcode' => '6001234567899',
                'before' => null,
                'name' => 'Orange Crush', 'brand' => 'Mazoe', 'size' => '2L', 'category_name' => 'Cold drinks',
            ]);
    });

    it('edits an entry that businesses agreed on, keeping where it came from', function () {
        SharedProduct::query()->create(['barcode' => '6001234567899', 'name' => 'coke 2l', 'status' => SharedProductStatus::Published, 'source' => SharedProductSource::Agreement]);

        $this->put(route('admin.catalogue.update', '6001234567899'), ['name' => 'Coca-Cola', 'brand' => '', 'size' => '2 L', 'category_name' => ''])
            ->assertSessionHasNoErrors();

        expect(SharedProduct::query()->sole())
            ->name->toBe('Coca-Cola')
            ->brand->toBeNull()
            ->size->toBe('2 L')
            ->source->toBe(SharedProductSource::Agreement)
            ->and(PlatformAuditEntry::query()->where('action', 'catalogue.published')->sole()->after['before'])
            ->toEqual(['name' => 'coke 2l', 'brand' => null, 'size' => null, 'category_name' => null, 'status' => 'published']);
    });

    it('checks the entry', function (array $form, string $field) {
        $this->put(route('admin.catalogue.update', '6001234567899'), array_merge(['name' => 'Coke', 'brand' => '', 'size' => '', 'category_name' => ''], $form))
            ->assertSessionHasErrors($field);
    })->with([
        'no name' => [['name' => ''], 'name'],
        'long name' => [['name' => str_repeat('a', 129)], 'name'],
        'long brand' => [['brand' => str_repeat('a', 65)], 'brand'],
        'long size' => [['size' => str_repeat('a', 33)], 'size'],
        'long category' => [['category_name' => str_repeat('a', 65)], 'category_name'],
    ]);

    it('rejects a barcode, so businesses agreeing never publish it', function () {
        sharedEntry('6001234567899', 'Coke');

        $this->post(route('admin.catalogue.reject', '6001234567899'))->assertSessionHasNoErrors();
        $this->post(route('admin.catalogue.reject', '6009876543219'))->assertSessionHasNoErrors();

        expect(SharedProduct::query()->where('barcode', '6001234567899')->sole()->status)->toBe(SharedProductStatus::Rejected)
            ->and(SharedProduct::query()->where('barcode', '6009876543219')->sole())
            ->status->toBe(SharedProductStatus::Rejected)
            ->name->toBe('')
            ->and(PlatformAuditEntry::query()->where('action', 'catalogue.rejected')->count())->toBe(2);
    });
});

describe('the CSV upload', function () {
    it('offers a template', function () {
        $response = $this->get(route('admin.catalogue.template'))->assertOk();

        expect($response->streamedContent())->toBe("Barcode,Name,Brand,Size,Category\n");
    });

    it('adds and changes entries, reports bad rows, and audits it', function () {
        sharedEntry('6001234567899', 'Coke');
        sharedEntry('6001112223336', 'Sprite', SharedProductStatus::Rejected);

        uploadSharedCsv([
            'barcode,name,brand,size,category',
            '6001234567899,Coca-Cola,Coca-Cola,2 L,Cold drinks',
            '6009876543219,Fanta Orange,,2 L,',
            '6001234567890,Bad check digit,,,',
            '2001234567893,Scale code,,,',
            '6004445556669,,,,',
            '6009876543219,Twice,,,',
            '6001112223336,Sprite,,,',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.catalogue.index'));

        expect(SharedProduct::query()->where('barcode', '6001234567899')->sole())
            ->name->toBe('Coca-Cola')->brand->toBe('Coca-Cola')->size->toBe('2 L')->category_name->toBe('Cold drinks')
            ->and(SharedProduct::query()->where('barcode', '6009876543219')->sole())
            ->name->toBe('Fanta Orange')->brand->toBeNull()->status->toBe(SharedProductStatus::Published)->source->toBe(SharedProductSource::Operator)
            ->and(SharedProduct::query()->count())->toBe(3);

        $result = session('catalogueImport');
        expect($result['added'])->toBe(1)
            ->and($result['changed'])->toBe(1)
            ->and($result['unchanged'])->toBe(0)
            ->and(array_column($result['errors'], 'row'))->toBe([4, 5, 6, 7, 8])
            ->and($result['errors'][4]['message'])->toContain('rejected')
            ->and(PlatformAuditEntry::query()->where('action', 'catalogue.imported')->sole()->after)
            ->toEqual(['file' => 'catalogue.csv', 'rows' => 7, 'added' => 1, 'changed' => 1, 'unchanged' => 0, 'errors' => 5]);
    });

    it('refuses a file without the Barcode and Name columns, or with one it does not know', function (string $header) {
        uploadSharedCsv([$header, '6001234567899,Coke'])->assertSessionHasErrors('file');

        expect(SharedProduct::query()->count())->toBe(0);
    })->with(['Name,Brand', 'Barcode,Brand', 'Barcode,Name,Price']);

    it('refuses more than 5,000 rows', function () {
        uploadSharedCsv(['Barcode,Name', ...array_fill(0, 5001, '6001234567899,Coke')])->assertSessionHasErrors('file');
    });
});
