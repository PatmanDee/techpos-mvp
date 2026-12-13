<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\Models\SupplierItem;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockCountEntry;
use App\Domain\Stock\Models\StockCountItem;
use App\Domain\Stock\Models\StockCountLine;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| CNT-01 to CNT-08, ADR 0029: stock takes in the back office. A count is set
| up (full, partial or cycle; blind or not; recount thresholds), started,
| counted by several people at once (entries add up), reviewed against what
| the ledger held at the moment each item was counted, recounted where the
| difference is too large, and posted: each difference becomes a
| count_correction movement dated when the item was counted.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14T08:00:00+02:00'));
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->shop = firstShop($this->business);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->where('user_id', $this->owner->id)->sole());
    $this->bakery = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Bakery']));
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150, categoryId: $this->bakery->id, barcode: '6001234567890');
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', costMinor: 200, variant: ['unit' => 'kg']);
    $this->nails = stockItem($this->business, 'Nails', 'NLS');
    $this->actingAs($this->owner);
});

/**
 * Moves stock in the main shop at a time, as a sale or delivery would.
 */
function countMove(string $variantId, string $quantity, string $at, string $type = 'sale', ?string $storeId = null): void
{
    inBusiness(test()->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: $storeId ?? test()->shop->id,
        variantId: $variantId,
        quantity: $quantity,
        reason: $type,
        sourceType: $type,
        sourceId: (string) Str::uuid7(),
        sourceLineId: (string) Str::uuid7(),
        occurredAt: CarbonImmutable::parse($at),
    )));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function countForm(array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid7(),
        'store_id' => test()->shop->id,
        'kind' => 'full',
        'category_ids' => [],
        'supplier_ids' => [],
        'variant_ids' => [],
        'size' => null,
        'blind' => false,
        'recount_over_quantity' => null,
        'recount_over_value' => null,
        'note' => null,
        ...$overrides,
    ];
}

/**
 * Sets up and starts a count; returns its id.
 *
 * @param  array<string, mixed>  $overrides
 */
function startedCount(array $overrides = []): string
{
    $form = countForm($overrides);
    test()->post(route('business.stock.counts.store'), $form)->assertSessionHasNoErrors();
    test()->post(route('business.stock.counts.start', $form['id']))->assertSessionHasNoErrors();

    return $form['id'];
}

function countEntry(string $countId, string $variantId, string $quantity, ?string $id = null): TestResponse
{
    return test()->post(route('business.stock.counts.entries', $countId), [
        'id' => $id ?? (string) Str::uuid7(),
        'variant_id' => $variantId,
        'quantity' => $quantity,
    ]);
}

function countOf(string $id): StockCount
{
    return inBusiness(test()->business, fn () => StockCount::query()->findOrFail($id));
}

/**
 * @return list<string>
 */
function countItems(string $id): array
{
    return inBusiness(test()->business, fn () => StockCountItem::query()->where('count_id', $id)->pluck('variant_id')->sort()->values()->all());
}

describe('setting up a count (CNT-01, CNT-04, CNT-07)', function () {
    it('saves a draft with its number, scope, blind setting and thresholds, once', function () {
        $form = countForm(['kind' => 'partial', 'category_ids' => [$this->bakery->id], 'blind' => true, 'recount_over_quantity' => '2', 'recount_over_value' => '5.00', 'note' => 'Month end']);

        $this->post(route('business.stock.counts.store'), $form)->assertRedirect(route('business.stock.counts.show', $form['id']));
        $this->post(route('business.stock.counts.store'), $form);

        $count = countOf($form['id']);
        expect(inBusiness($this->business, fn () => StockCount::query()->count()))->toBe(1)
            ->and($count->label())->toBe('CNT-000001')
            ->and($count->status->value)->toBe('draft')
            ->and($count->scope)->toEqual(['category_ids' => [$this->bakery->id], 'supplier_ids' => [], 'variant_ids' => []])
            ->and($count->blind)->toBeTrue()
            ->and($count->recount_over_quantity)->toBe('2.000')
            ->and($count->recount_over_value_minor)->toBe(500)
            ->and(audited($this->business, 'stock.count_created')->after)->toMatchArray(['number' => 'CNT-000001', 'shop' => 'Main shop']);
    });

    it('needs something to count in a partial count', function () {
        $this->post(route('business.stock.counts.store'), countForm(['kind' => 'partial']))->assertSessionHasErrors('scope');
    });

    it('refuses another business\'s category, an archived shop and items that keep no stock', function () {
        $theirs = inBusiness(createBusiness('Shop B', 'BYO1'), fn () => Category::query()->create(['name' => 'Theirs']));
        $service = stockItem($this->business, 'Delivery', 'DLV', variant: ['track_stock' => false]);
        $closed = inBusiness($this->business, fn () => Store::query()->forceCreate(['name' => 'Closed', 'code' => 'CLS1', 'archived_at' => now()]));

        $this->post(route('business.stock.counts.store'), countForm(['kind' => 'partial', 'category_ids' => [$theirs->id]]))->assertSessionHasErrors('category_ids');
        $this->post(route('business.stock.counts.store'), countForm(['kind' => 'partial', 'variant_ids' => [$service->id]]))->assertSessionHasErrors('variant_ids');
        $this->post(route('business.stock.counts.store'), countForm(['store_id' => $closed->id]))->assertSessionHasErrors('store_id');
    });

    it('changes a draft, but not a count that has started', function () {
        $form = countForm();
        $this->post(route('business.stock.counts.store'), $form);

        $this->put(route('business.stock.counts.update', $form['id']), countForm(['id' => $form['id'], 'blind' => true]))->assertSessionHasNoErrors();
        expect(countOf($form['id'])->blind)->toBeTrue();

        $this->post(route('business.stock.counts.start', $form['id']));
        $this->put(route('business.stock.counts.update', $form['id']), countForm(['id' => $form['id']]))->assertSessionHasErrors('count');
    });
});

describe('starting a count', function () {
    it('lists every item that keeps stock in a full count', function () {
        stockItem($this->business, 'Delivery', 'DLV', variant: ['track_stock' => false]);
        $id = startedCount();

        expect(countItems($id))->toEqualCanonicalizing([$this->bread->id, $this->sugar->id, $this->nails->id])
            ->and(countOf($id)->status->value)->toBe('counting')
            ->and(audited($this->business, 'stock.count_started')->after)->toMatchArray(['items' => 3]);
    });

    it('lists the items of chosen categories, suppliers and items in a partial count', function () {
        $supplier = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Bulawayo Wholesalers']));
        inBusiness($this->business, fn () => SupplierItem::query()->create(['supplier_id' => $supplier->id, 'variant_id' => $this->sugar->id, 'last_received_at' => now()]));

        expect(countItems(startedCount(['kind' => 'partial', 'category_ids' => [$this->bakery->id]])))->toBe([$this->bread->id]);
        expect(countItems(startedCount(['kind' => 'partial', 'supplier_ids' => [$supplier->id]])))->toBe([$this->sugar->id]);
        expect(countItems(startedCount(['kind' => 'partial', 'variant_ids' => [$this->nails->id]])))->toBe([$this->nails->id]);
    });

    it('picks the items longest without a count for a cycle count, never counted first', function () {
        $first = startedCount(['kind' => 'partial', 'variant_ids' => [$this->bread->id, $this->sugar->id]]);
        countEntry($first, $this->bread->id, '1');
        $this->travel(5)->minutes();
        countEntry($first, $this->sugar->id, '1');
        $this->post(route('business.stock.counts.finish', $first));
        $this->post(route('business.stock.counts.post', $first))->assertSessionHasNoErrors();

        expect(countItems(startedCount(['kind' => 'cycle', 'size' => 2])))->toEqualCanonicalizing([$this->nails->id, $this->bread->id]);
    });

    it('refuses to count an item that another open count in the shop is counting', function () {
        $first = startedCount(['kind' => 'partial', 'variant_ids' => [$this->bread->id]]);
        $form = countForm();
        $this->post(route('business.stock.counts.store'), $form);

        $this->post(route('business.stock.counts.start', $form['id']))->assertSessionHasErrors(['count' => 'CNT-000001 is already counting some of these items in this shop. Finish or cancel it first.']);

        $this->post(route('business.stock.counts.cancel', $first));
        $this->post(route('business.stock.counts.start', $form['id']))->assertSessionHasNoErrors();
    });

    it('says when there is nothing to count', function () {
        $empty = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Empty']));
        $form = countForm(['kind' => 'partial', 'category_ids' => [$empty->id]]);
        $this->post(route('business.stock.counts.store'), $form);

        $this->post(route('business.stock.counts.start', $form['id']))->assertSessionHasErrors('count');
    });
});

describe('counting (CNT-02, CNT-03)', function () {
    it('adds up what everyone counts, and saves each entry once', function () {
        $id = startedCount();
        $clerk = stockPerson($this->business, [Permission::CountStock], 'Rudo Banda');
        $entry = (string) Str::uuid7();

        countEntry($id, $this->bread->id, '1', $entry)->assertSessionHasNoErrors();
        countEntry($id, $this->bread->id, '1', $entry);
        countEntry($id, $this->bread->id, '1');
        $this->actingAs($clerk);
        countEntry($id, $this->bread->id, '12')->assertSessionHasNoErrors();

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/counts/show')
            ->where('items.0.name', 'Bread')
            ->where('items.0.counted', '14')
            ->where('items.0.mine', '12')
            ->where('progress', ['counted' => 1, 'total' => 3]));
    });

    it('takes back a mistake with a negative entry, never below zero', function () {
        $id = startedCount();
        countEntry($id, $this->bread->id, '5');

        countEntry($id, $this->bread->id, '-2')->assertSessionHasNoErrors();
        countEntry($id, $this->bread->id, '-4')->assertSessionHasErrors('quantity');

        expect(inBusiness($this->business, fn () => StockCountEntry::query()->where('count_id', $id)->sum('quantity')))->toEqual('3.000');
    });

    it('records zero for an item that is not there', function () {
        $id = startedCount();

        countEntry($id, $this->nails->id, '0')->assertSessionHasNoErrors();

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page->where('items.1.name', 'Nails')->where('items.1.counted', '0'));
    });

    it('takes fractions only for items sold by measure', function () {
        $id = startedCount();

        countEntry($id, $this->sugar->id, '1.25')->assertSessionHasNoErrors();
        countEntry($id, $this->bread->id, '1.5')->assertSessionHasErrors('quantity');
    });

    it('adds an item found outside the scope to the count', function () {
        $id = startedCount(['kind' => 'partial', 'variant_ids' => [$this->bread->id]]);

        countEntry($id, $this->nails->id, '3')->assertSessionHasNoErrors();

        expect(countItems($id))->toEqualCanonicalizing([$this->bread->id, $this->nails->id])
            ->and(inBusiness($this->business, fn () => StockCountItem::query()->where('variant_id', $this->nails->id)->sole()->added_during_count))->toBeTrue();
    });

    it('takes no entry before the count starts or once it is in review', function () {
        $form = countForm();
        $this->post(route('business.stock.counts.store'), $form);
        countEntry($form['id'], $this->bread->id, '1')->assertSessionHasErrors('count');

        $this->post(route('business.stock.counts.start', $form['id']));
        $this->post(route('business.stock.counts.finish', $form['id']));
        countEntry($form['id'], $this->bread->id, '1')->assertSessionHasErrors('count');
    });

    it('finds items to count by name, SKU or barcode', function () {
        $found = $this->getJson(route('business.stock.counts.lookup', ['q' => '6001234567890']))->assertOk()->json('items');

        expect($found)->toHaveCount(1)
            ->and($found[0])->toMatchArray(['variant_id' => $this->bread->id, 'name' => 'Bread', 'unit' => 'each', 'fractions' => false, 'exact' => true]);
    });
});

describe('what was expected (CNT-04, CNT-05)', function () {
    it('takes the expected quantity at the moment each item was counted, so sales go on', function () {
        countMove($this->bread->id, '10', '2026-12-14T07:00:00+02:00', 'adjustment');
        $id = startedCount();

        $this->travelTo(CarbonImmutable::parse('2026-12-14T09:00:00+02:00'));
        countMove($this->bread->id, '-2', '2026-12-14T08:30:00+02:00');
        countEntry($id, $this->bread->id, '7');
        // Sold after the bread was counted: not part of what was expected.
        countMove($this->bread->id, '-1', '2026-12-14T09:10:00+02:00');
        // Sold before it was counted, on a till that syncs late: part of it.
        countMove($this->bread->id, '-1', '2026-12-14T08:45:00+02:00');
        $this->post(route('business.stock.counts.finish', $id));

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.expected', '7')
            ->where('items.0.counted', '7')
            ->where('items.0.variance', '0'));
    });

    it('hides expected quantities and differences on a blind count until review, and in review from people who may not adjust', function () {
        countMove($this->bread->id, '10', '2026-12-14T07:00:00+02:00', 'adjustment');
        $id = startedCount(['blind' => true]);
        countEntry($id, $this->bread->id, '8');
        $clerk = stockPerson($this->business, [Permission::CountStock]);

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.expected', null)->where('items.0.variance', null));
        $this->actingAs($clerk)->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.expected', null));

        $this->actingAs($this->owner)->post(route('business.stock.counts.finish', $id));

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.expected', '10')->where('items.0.variance', '-2'));
        $this->actingAs($clerk)->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.expected', null)->where('items.0.variance', null)->where('totals', null));
    });

    it('shows expected quantities while counting when the count is not blind', function () {
        countMove($this->bread->id, '10', '2026-12-14T07:00:00+02:00', 'adjustment');
        $id = startedCount();

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page->where('items.0.expected', '10'));
    });

    it('names the shop\'s tills that have not synced since items were counted', function () {
        $till = addDevice($this->business, 'POS1', $this->shop);
        inBusiness($this->business, fn () => DB::table('devices')->where('id', $till->id)->update(['last_sync_at' => '2026-12-14T05:30:00Z']));
        $id = startedCount();
        $this->travel(30)->minutes();
        countEntry($id, $this->bread->id, '1');
        $this->post(route('business.stock.counts.finish', $id));

        $this->get(route('business.stock.counts.show', $id))->assertInertia(fn (Assert $page) => $page->where('unsynced', [$till->name]));
    });
});

describe('review and recounts (CNT-06, CNT-07)', function () {
    beforeEach(function () {
        countMove($this->bread->id, '10', '2026-12-14T07:00:00+02:00', 'adjustment');
        countMove($this->sugar->id, '2', '2026-12-14T07:00:00+02:00', 'adjustment');
        countMove($this->nails->id, '5', '2026-12-14T07:00:00+02:00', 'adjustment');
        $this->count = startedCount(['recount_over_quantity' => '2', 'recount_over_value' => '1.00']);
        countEntry($this->count, $this->bread->id, '7');
        countEntry($this->count, $this->sugar->id, '2.5');
        countEntry($this->count, $this->nails->id, '6');
        $this->post(route('business.stock.counts.finish', $this->count));
    });

    it('shows each difference, its value at cost, and gains, losses and net shrinkage', function () {
        $this->get(route('business.stock.counts.show', $this->count))->assertInertia(fn (Assert $page) => $page
            ->where('count.status', 'review')
            ->where('items.0.name', 'Bread')
            ->where('items.0.variance', '-3')
            ->where('items.0.value', '-4.50')
            ->where('items.0.over', true)
            ->where('items.2.name', 'Sugar')
            ->where('items.2.variance', '0.5')
            ->where('items.2.value', '1.00')
            ->where('items.2.over', false)
            ->where('items.1.name', 'Nails')
            ->where('items.1.value', null)
            ->where('totals', ['gains' => '1.00', 'losses' => '-4.50', 'net' => '-3.50', 'uncosted' => 1, 'currency' => 'USD']));
    });

    it('hides values from people who may not see costs', function () {
        $manager = stockPerson($this->business, [Permission::CountStock, Permission::AdjustStock]);

        $this->actingAs($manager)->get(route('business.stock.counts.show', $this->count))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.variance', '-3')
            ->where('items.0.value', null)
            ->where('totals', null));
    });

    it('asks for a recount: the items start a new round and the count goes back to counting', function () {
        $this->post(route('business.stock.counts.recount', $this->count), ['variant_ids' => [$this->bread->id]])->assertSessionHasNoErrors();

        expect(countOf($this->count)->status->value)->toBe('counting');
        $this->get(route('business.stock.counts.show', $this->count))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.round', 2)
            ->where('items.0.recount', true)
            ->where('items.0.counted', null)
            ->where('items.2.counted', '2.5'));

        countEntry($this->count, $this->bread->id, '10');
        $this->post(route('business.stock.counts.finish', $this->count));

        $this->get(route('business.stock.counts.show', $this->count))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.counted', '10')->where('items.0.variance', '0'));
        expect(audited($this->business, 'stock.count_recount')->after)->toMatchArray(['items' => 1]);
    });

    it('reopens a count for more counting', function () {
        $this->post(route('business.stock.counts.reopen', $this->count))->assertSessionHasNoErrors();

        expect(countOf($this->count)->status->value)->toBe('counting');
    });
});

describe('posting (CNT-08)', function () {
    beforeEach(function () {
        countMove($this->bread->id, '10', '2026-12-14T07:00:00+02:00', 'adjustment');
        countMove($this->nails->id, '5', '2026-12-14T07:00:00+02:00', 'adjustment');
        $this->count = startedCount();
        $this->travelTo(CarbonImmutable::parse('2026-12-14T09:00:00+02:00'));
        countEntry($this->count, $this->bread->id, '7');
        countEntry($this->count, $this->sugar->id, '0');
        countMove($this->bread->id, '-1', '2026-12-14T09:30:00+02:00');
        $this->post(route('business.stock.counts.finish', $this->count));
    });

    it('corrects the ledger by each difference, dated when the item was counted, once', function () {
        $this->post(route('business.stock.counts.post', $this->count))->assertRedirect(route('business.stock.counts.show', $this->count));
        $this->post(route('business.stock.counts.post', $this->count));

        $movement = inBusiness($this->business, fn () => StockMovement::query()->where('source_type', 'stock_count')->sole());
        expect($movement->variant_id)->toBe($this->bread->id)
            ->and($movement->quantity)->toBe('-3.000')
            ->and($movement->reason)->toBe('count_correction')
            ->and($movement->unit_cost_minor)->toBe(150)
            ->and($movement->membership_id)->toBe($this->ownerMembership->id)
            ->and($movement->occurred_at->toIso8601String())->toBe('2026-12-14T07:00:00+00:00')
            // Counted 7 at 09:00, then 1 sold.
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('6.000')
            ->and(countOf($this->count)->status->value)->toBe('posted');
    });

    it('stores each counted item\'s result, and leaves items not counted as they are', function () {
        $this->post(route('business.stock.counts.post', $this->count));

        $lines = inBusiness($this->business, fn () => StockCountLine::query()->where('count_id', $this->count)->get()->keyBy('variant_id'));
        expect($lines)->toHaveCount(2)
            ->and($lines[$this->bread->id]->only(['expected', 'counted', 'variance', 'unit_cost_minor', 'variance_value_minor']))
            ->toBe(['expected' => '10.000', 'counted' => '7.000', 'variance' => '-3.000', 'unit_cost_minor' => 150, 'variance_value_minor' => -450])
            ->and($lines[$this->sugar->id]->variance)->toBe('0.000')
            ->and(levelOf($this->business, $this->shop->id, $this->nails->id))->toBe('5.000')
            ->and(audited($this->business, 'stock.counted')->after)->toMatchArray(['number' => 'CNT-000001', 'items' => 2, 'changed' => 1]);
    });

    it('shows the stored results once posted, and the count among the item\'s movements', function () {
        $this->post(route('business.stock.counts.post', $this->count));
        // A late sale made before the count changes nothing stored.
        countMove($this->bread->id, '-1', '2026-12-14T08:15:00+02:00');

        $this->get(route('business.stock.counts.show', $this->count))->assertInertia(fn (Assert $page) => $page
            ->where('count.status', 'posted')
            ->where('items.0.name', 'Bread')
            ->where('items.0.expected', '10')
            ->where('items.0.variance', '-3')
            ->where('items.1.name', 'Nails')
            ->where('items.1.counted', null)
            ->where('totals.net', '-4.50'));

        $this->get(route('business.stock.show', ['variant' => $this->bread->id, 'type' => 'stock_count']))->assertInertia(fn (Assert $page) => $page
            ->has('movements', 1)
            ->where('movements.0.type', 'stock_count')
            ->where('movements.0.stock_count', 'CNT-000001')
            ->where('movements.0.stock_count_id', $this->count));
    });

    it('cancels a count without moving stock, and never posts it afterwards', function () {
        $this->post(route('business.stock.counts.cancel', $this->count))->assertSessionHasNoErrors();
        $this->post(route('business.stock.counts.post', $this->count))->assertSessionHasErrors('count');

        expect(inBusiness($this->business, fn () => StockMovement::query()->where('source_type', 'stock_count')->count()))->toBe(0)
            ->and(countOf($this->count)->status->value)->toBe('cancelled');
    });
});

describe('who may do what', function () {
    it('lets people who count set up, start, count and finish, but not post, recount or cancel a started count', function () {
        $clerk = stockPerson($this->business, [Permission::CountStock]);
        $this->actingAs($clerk);
        $form = countForm();

        $this->post(route('business.stock.counts.store'), $form)->assertSessionHasNoErrors();
        $this->post(route('business.stock.counts.start', $form['id']))->assertSessionHasNoErrors();
        countEntry($form['id'], $this->bread->id, '1')->assertSessionHasNoErrors();
        $this->post(route('business.stock.counts.finish', $form['id']))->assertSessionHasNoErrors();

        $this->post(route('business.stock.counts.post', $form['id']))->assertForbidden();
        $this->post(route('business.stock.counts.recount', $form['id']), ['variant_ids' => [$this->bread->id]])->assertForbidden();
        $this->post(route('business.stock.counts.reopen', $form['id']))->assertForbidden();
        $this->post(route('business.stock.counts.cancel', $form['id']))->assertForbidden();
    });

    it('lets people who count cancel a draft', function () {
        $clerk = stockPerson($this->business, [Permission::CountStock]);
        $form = countForm();
        $this->actingAs($clerk)->post(route('business.stock.counts.store'), $form);

        $this->post(route('business.stock.counts.cancel', $form['id']))->assertSessionHasNoErrors();
    });

    it('keeps out people without stock rights', function () {
        $cashier = stockPerson($this->business, [Permission::Sell]);
        $this->actingAs($cashier)->get(route('business.stock.counts.index'))->assertForbidden();
        $this->post(route('business.stock.counts.store'), countForm())->assertForbidden();
    });

    it('needs the Inventory module', function () {
        $plan = plan('shop');
        $plan->forceFill(['modules' => ['core', 'selling']])->save();
        setLicence($this->business, ['plan_id' => $plan->id]);

        $this->get(route('business.stock.counts.index'))->assertForbidden();
        $this->post(route('business.stock.counts.store'), countForm())->assertForbidden();
    });

    it('does not show another business\'s count', function () {
        $id = startedCount();
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other)->get(route('business.stock.counts.show', $id))->assertNotFound();
    });
});

describe('the list and the pages', function () {
    it('lists counts, newest first, filtered by shop and status', function () {
        startedCount(['kind' => 'partial', 'variant_ids' => [$this->bread->id]]);
        $this->post(route('business.stock.counts.store'), countForm(['kind' => 'partial', 'variant_ids' => [$this->nails->id]]));

        $this->get(route('business.stock.counts.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/counts/index')
            ->has('counts', 2)
            ->where('counts.0.number', 'CNT-000002')
            ->where('counts.0.status', 'draft')
            ->where('counts.1.status', 'counting')
            ->where('counts.1.items', 1)
            ->where('counts.1.counted', 0)
            ->where('canCount', true));

        $this->get(route('business.stock.counts.index', ['status' => 'counting']))->assertInertia(fn (Assert $page) => $page->has('counts', 1));
    });

    it('offers shops, categories and suppliers on the form', function () {
        $this->get(route('business.stock.counts.create'))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/counts/create')
            ->where('shops.0.name', 'Main shop')
            ->where('categories', [['id' => $this->bakery->id, 'name' => 'Bakery']])
            ->where('baseCurrency', 'USD')
            ->where('cycleSize', 20));
    });

    it('says what happened in Activity, without amounts', function () {
        $id = startedCount();
        countEntry($id, $this->bread->id, '1');
        $this->post(route('business.stock.counts.finish', $id));
        $this->post(route('business.stock.counts.post', $id));

        $summaries = array_column($this->get(route('business.activity', ['area' => 'stock']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toContain('Set up stock count CNT-000001 in Main shop')
            ->and($summaries)->toContain('Started stock count CNT-000001 in Main shop: 3 items to count')
            ->and($summaries)->toContain('Finished counting CNT-000001 in Main shop')
            ->and($summaries)->toContain('Posted stock count CNT-000001 in Main shop: 1 item counted, 1 changed');
    });
});

it('never changes or deletes what was counted or posted', function (string $table) {
    $id = startedCount();
    countEntry($id, $this->bread->id, '1');
    $this->post(route('business.stock.counts.finish', $id));
    $this->post(route('business.stock.counts.post', $id));

    inBusiness($this->business, function () use ($table) {
        expect(fn () => DB::transaction(fn () => DB::update("update {$table} set business_id = business_id")))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete("delete from {$table}")))->toThrow(QueryException::class, 'append-only');
    });
})->with(['stock_count_entries', 'stock_count_lines']);

describe('tenant isolation', function () {
    beforeEach(function () {
        $id = startedCount();
        countEntry($id, $this->bread->id, '1');
        $this->post(route('business.stock.counts.finish', $id));
        $this->post(route('business.stock.counts.post', $id));
        $this->countId = $id;
        $this->b = createBusiness('Shop B', 'BYO1');
        inBusiness($this->b);
    });

    it('hides another business\'s counts', function (string $table) {
        expect(count(DB::select("select id from {$table} where business_id = ?", [$this->business->id])))->toBe(0);
    })->with(['stock_counts', 'stock_count_items', 'stock_count_entries', 'stock_count_lines']);

    it('refuses to write a count for another business, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            "insert into stock_counts (id, business_id, number, store_id, kind, scope, status, created_at, updated_at) values (gen_random_uuid(), ?, 99, ?, 'full', '{}', 'draft', now(), now())",
            [$this->business->id, $this->shop->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('refuses to write an entry into another business\'s count, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            'insert into stock_count_entries (id, business_id, count_id, variant_id, round, quantity, occurred_at) values (gen_random_uuid(), ?, ?, ?, 1, 1, now())',
            [$this->business->id, $this->countId, $this->bread->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('lists no audit entry of another business', function () {
        expect(AuditLogEntry::query()->where('action', 'stock.counted')->count())->toBe(0);
    });
});
