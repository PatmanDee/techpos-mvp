<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
| INV-01, INV-05, INV-06, INV-07, INV-08, LOC-03, ADR 0027: the stock levels
| list, one item's stock and movements, the bell, the sidebar badge and
| the activity sentence.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->shop = firstShop($this->business);
    $this->bakery = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Bakery']));
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150, variant: ['low_stock_at' => '5'], categoryId: $this->bakery->id);
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', costMinor: 200, variant: ['unit' => 'kg']);
    $this->nails = stockItem($this->business, 'Nails', 'NLS');
    $this->actingAs($this->owner);
});

function stockMove(string $variantId, string $quantity, ?string $storeId = null, string $type = 'adjustment', string $reason = 'opening', string $at = '2026-12-01T09:00:00+02:00', ?string $sourceId = null): void
{
    inBusiness(test()->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: $storeId ?? test()->shop->id,
        variantId: $variantId,
        quantity: $quantity,
        reason: $reason,
        sourceType: $type,
        sourceId: $sourceId ?? (string) Str::uuid7(),
        sourceLineId: (string) Str::uuid7(),
        occurredAt: CarbonImmutable::parse($at),
        membershipId: test()->ownerMembership->id,
    )));
}

describe('the stock levels list', function () {
    beforeEach(function () {
        stockMove($this->bread->id, '4');
        stockMove($this->sugar->id, '12.5');
        stockMove($this->nails->id, '-2');
    });

    it('lists every item that keeps stock with its level, status and value', function () {
        stockItem($this->business, 'Haircut', 'CUT', variant: ['track_stock' => false]);
        stockItem($this->business, 'Old stock', 'OLD', variant: ['archived_at' => now()]);
        stockItem($this->business, 'Paint', 'PNT', costMinor: 900);

        $this->get(route('business.stock.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/index')
            ->has('items', 4)
            ->where('items.0.name', 'Bread')
            ->where('items.0.category', 'Bakery')
            ->where('items.0.on_hand', '4')
            ->where('items.0.low_stock_at', '5')
            ->where('items.0.status', 'low')
            ->where('items.0.value', '6.00')
            ->where('items.0.last_moved_at', '2026-12-01T07:00:00+00:00')
            ->where('items.1.name', 'Nails')
            ->where('items.1.status', 'below_zero')
            ->where('items.1.value', null)
            ->where('items.2.name', 'Paint')
            ->where('items.2.on_hand', '0')
            ->where('items.2.status', 'out')
            ->where('items.2.last_moved_at', null)
            ->where('items.3.on_hand', '12.5')
            ->where('items.3.status', null)
            ->where('items.3.value', '25.00')
            ->where('summary', ['items' => 4, 'low' => 1, 'out' => 1, 'below_zero' => 1])
            ->where('filters.store_id', $this->shop->id)
            ->where('canAdjust', true)
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('stockValue', ['value' => '31.00', 'uncosted' => 0])));
    });

    it('filters by status, category and search, and sorts by stock on hand', function () {
        $names = fn (array $query): array => array_column(
            $this->get(route('business.stock.index', $query))->viewData('page')['props']['items'],
            'name',
        );

        expect($names(['status' => 'below_zero']))->toBe(['Nails'])
            ->and($names(['status' => 'low']))->toBe(['Bread'])
            ->and($names(['category_id' => $this->bakery->id]))->toBe(['Bread'])
            ->and($names(['q' => 'sug']))->toBe(['Sugar'])
            ->and($names(['q' => 'NL']))->toBe(['Nails'])
            ->and($names(['sort' => 'on_hand', 'direction' => 'desc']))->toBe(['Sugar', 'Bread', 'Nails']);
    });

    it('shows all shops together or one shop at a time (LOC-03)', function () {
        $second = inBusiness($this->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']));
        stockMove($this->bread->id, '10', $second->id);

        $this->get(route('business.stock.index'))->assertInertia(fn (Assert $page) => $page
            ->where('filters.store_id', null)
            ->where('items.0.on_hand', '14')
            ->has('shops', 2));

        $this->get(route('business.stock.index', ['store_id' => $second->id]))->assertInertia(fn (Assert $page) => $page
            ->where('filters.store_id', $second->id)
            ->where('items.0.on_hand', '10')
            ->where('summary.below_zero', 0));
    });

    it('leaves values out for people who may not see costs', function () {
        $clerk = stockPerson($this->business, [Permission::CountStock]);

        $this->actingAs($clerk)->get(route('business.stock.index'))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.value', null)
            ->where('canSeeCosts', false)
            ->where('canAdjust', false)
            ->missing('stockValue'));
    });

    it('does not count stock of another business', function () {
        $other = createBusiness('Other', 'OTH1');
        $theirs = stockItem($other, 'Bread', 'BRD');
        inBusiness($other, fn () => app(StockLedger::class)->move(new StockMove(
            storeId: firstShop($other)->id, variantId: $theirs->id, quantity: '99', reason: 'opening',
            sourceType: 'adjustment', sourceId: (string) Str::uuid7(), sourceLineId: (string) Str::uuid7(), occurredAt: CarbonImmutable::now(),
        )));
        app(TenantContext::class)->forget();

        $this->get(route('business.stock.index'))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.on_hand', '4')
            ->where('summary.items', 3));
    });
});

describe('one item\'s stock (INV-08)', function () {
    beforeEach(function () {
        $this->cashier = User::factory()->create(['name' => 'Chipo Dube']);
        $this->cashierMembership = addMember($this->business, $this->cashier);
    });

    it('shows its level in each shop and its movements, newest first, with what they came from', function () {
        $this->post(route('business.stock.adjustments.store'), [
            'id' => $adjustmentId = (string) Str::uuid7(),
            'store_id' => $this->shop->id,
            'reason' => 'opening',
            'note' => 'First count',
            'lines' => [['variant_id' => $this->bread->id, 'mode' => 'set', 'quantity' => '20']],
        ])->assertRedirect();

        [$device, $this->token] = syncDevice($this->business);
        upload(saleItems(
            sale: ['receipt_number' => 'MBR1-POS1-000007', 'cashier_membership_id' => $this->cashierMembership->id],
            line: ['item_id' => $this->bread->id, 'quantity' => '3', 'unit_price_minor' => 950],
        ))->assertOk();
        app('auth')->forgetGuards();
        $this->actingAs($this->owner);

        $this->get(route('business.stock.show', $this->bread->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/show')
            ->where('item.name', 'Bread')
            ->where('levels.0.on_hand', '17')
            ->where('levels.0.status', null)
            ->where('total', '17')
            ->where('value', '25.50')
            ->has('movements', 2)
            ->where('movements.0.type', 'adjustment')
            ->where('movements.0.reason', 'opening')
            ->where('movements.0.change', '20')
            ->where('movements.0.note', 'First count')
            ->where('movements.0.adjustment_id', $adjustmentId)
            ->where('movements.0.by', 'Tendai Moyo')
            ->where('movements.1.type', 'sale')
            ->where('movements.1.change', '-3')
            ->where('movements.1.receipt', 'MBR1-POS1-000007')
            ->where('movements.1.by', 'Chipo Dube'));
    });

    it('filters movements by type, person, shop and dates', function () {
        stockMove($this->bread->id, '5', at: '2026-12-01T09:00:00+02:00');
        stockMove($this->bread->id, '-1', type: 'sale', reason: 'sale', at: '2026-12-03T09:00:00+02:00');
        stockMove($this->bread->id, '-2', type: 'sale', reason: 'sale', at: '2026-12-04T01:00:00+02:00');

        $count = fn (array $query): int => count($this->get(route('business.stock.show', [$this->bread->id, ...$query]))->viewData('page')['props']['movements']);

        expect($count([]))->toBe(3)
            ->and($count(['type' => 'sale']))->toBe(2)
            ->and($count(['type' => 'adjustment']))->toBe(1)
            ->and($count(['person' => $this->ownerMembership->id]))->toBe(3)
            ->and($count(['person' => $this->cashierMembership->id]))->toBe(0)
            ->and($count(['store_id' => $this->shop->id]))->toBe(3)
            // Days are in Harare: 01:00 on the 4th is the 4th, not the 3rd.
            ->and($count(['from' => '2026-12-03', 'to' => '2026-12-03']))->toBe(1)
            ->and($count(['from' => '2026-12-04']))->toBe(1);
    });

    it('does not show another business\'s item', function () {
        $theirs = stockItem(createBusiness('Other', 'OTH1'), 'Bread', 'BRD');

        $this->get(route('business.stock.show', $theirs->id))->assertNotFound();
    });
});

describe('what needs attention (INV-05, INV-06)', function () {
    it('tells people who see stock about items below zero and running low', function () {
        stockMove($this->bread->id, '3');
        stockMove($this->sugar->id, '-1');

        $notices = collect($this->getJson(route('business.notifications'))->json('notices'))->keyBy('key');

        expect($notices->get('stock-below-zero'))->toMatchArray(['tone' => 'danger', 'href' => route('business.stock.index', ['status' => 'below_zero'])])
            ->and($notices->get('stock-low'))->toMatchArray(['tone' => 'warning', 'href' => route('business.stock.index', ['status' => 'low'])]);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('navCounts.stock_attention', 2));
    });

    it('says nothing when stock is fine, and nothing to people who do not see stock', function () {
        stockMove($this->bread->id, '30');

        expect(collect($this->getJson(route('business.notifications'))->json('notices'))->pluck('key')->all())
            ->not->toContain('stock-low', 'stock-below-zero');

        stockMove($this->sugar->id, '-1');
        $person = stockPerson($this->business, [Permission::ManageEmployees]);

        expect(collect($this->actingAs($person)->getJson(route('business.notifications'))->json('notices'))->pluck('key')->all())
            ->not->toContain('stock-below-zero');
        $this->actingAs($person)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('navCounts.stock_attention', null));
    });
});

it('describes an adjustment in Activity, under Stock', function () {
    $this->post(route('business.stock.adjustments.store'), [
        'id' => (string) Str::uuid7(),
        'store_id' => $this->shop->id,
        'reason' => 'damaged',
        'note' => null,
        'lines' => [['variant_id' => $this->bread->id, 'mode' => 'remove', 'quantity' => '2']],
    ])->assertRedirect();

    $entries = $this->get(route('business.activity', ['area' => 'stock']))->viewData('page')['props']['entries'];

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['summary'])->toBe('Adjusted stock in Main shop: 1 item, damaged')
        ->and($entries[0]['area'])->toBe('stock');
});
