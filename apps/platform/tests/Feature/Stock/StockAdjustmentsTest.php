<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockAdjustmentLine;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| INV-03, EMP-05, LPV-03, ADR 0027: stock adjustments in the back office.
| A reason is required (opening stock, damaged, expired, theft, own use,
| correction, other); a note too for "other". Losses only take stock out;
| opening stock and corrections may set the count, which the server works
| out from the level it holds. Every adjustment is append-only, moves the
| ledger and is audited.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->shop = firstShop($this->business);
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150);
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', costMinor: 200, variant: ['unit' => 'kg']);
    $this->actingAs($this->owner);
});

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function adjustment(array $lines, string $reason = 'opening', array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid7(),
        'store_id' => test()->shop->id,
        'reason' => $reason,
        'note' => null,
        'lines' => $lines,
        ...$overrides,
    ];
}

/**
 * @return array{variant_id: string, mode: string, quantity: string}
 */
function adjustLine(string $variantId, string $mode, string $quantity): array
{
    return ['variant_id' => $variantId, 'mode' => $mode, 'quantity' => $quantity];
}

/**
 * @param  array<string, mixed>  $form
 */
function saveAdjustment(array $form): TestResponse
{
    return test()->post(route('business.stock.adjustments.store'), $form);
}

function breadLevel(): ?string
{
    return levelOf(test()->business, test()->shop->id, test()->bread->id);
}

describe('saving an adjustment', function () {
    it('loads opening stock by setting the count', function () {
        $form = adjustment([adjustLine($this->bread->id, 'set', '12'), adjustLine($this->sugar->id, 'set', '2.5')]);

        saveAdjustment($form)->assertRedirect(route('business.stock.adjustments.show', $form['id']));

        inBusiness($this->business);
        $saved = StockAdjustment::query()->sole();
        $ownerMembership = Membership::query()->where('user_id', $this->owner->id)->sole();

        expect($saved)
            ->id->toBe($form['id'])
            ->reason->value->toBe('opening')
            ->store_id->toBe($this->shop->id)
            ->device_id->toBeNull()
            ->membership_id->toBe($ownerMembership->id)
            ->and(StockAdjustmentLine::query()->orderBy('position')->get()->map(fn ($line) => [$line->quantity, $line->counted_quantity, $line->unit_cost_minor])->all())
            ->toBe([['12.000', '12.000', 150], ['2.500', '2.500', 200]])
            ->and(breadLevel())->toBe('12.000')
            ->and(levelOf($this->business, $this->shop->id, $this->sugar->id))->toBe('2.500');

        $movement = StockMovement::query()->where('variant_id', $this->bread->id)->sole();
        expect($movement)
            ->source_type->toBe('adjustment')
            ->source_id->toBe($form['id'])
            ->reason->toBe('opening')
            ->membership_id->toBe($ownerMembership->id)
            ->unit_cost_minor->toBe(150);
    });

    it('takes damaged stock out', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '12')]));
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'remove', '2')], 'damaged', ['note' => 'Dropped a tray']))->assertRedirect();

        inBusiness($this->business);
        $damaged = StockAdjustment::query()->where('reason', 'damaged')->sole();

        expect($damaged->note)->toBe('Dropped a tray')
            ->and(StockAdjustmentLine::query()->where('adjustment_id', $damaged->id)->sole())
            ->quantity->toBe('-2.000')->counted_quantity->toBeNull()
            ->and(breadLevel())->toBe('10.000');
    });

    it('sets a count from the level the server holds, sales included', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'remove', '3')], 'correction'));
        expect(breadLevel())->toBe('-3.000');

        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '5')], 'correction'));

        inBusiness($this->business);
        expect(StockAdjustmentLine::query()->latest('created_at')->latest('id')->first())
            ->quantity->toBe('8.000')->counted_quantity->toBe('5.000')
            ->and(breadLevel())->toBe('5.000');
    });

    it('records a count that matches without moving stock', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '4')]));
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '4')], 'correction'))->assertRedirect();

        inBusiness($this->business);
        expect(StockAdjustment::query()->count())->toBe(2)
            ->and(StockMovement::query()->count())->toBe(1)
            ->and(breadLevel())->toBe('4.000');
    });

    it('saves nothing twice when the same form is sent again', function () {
        $form = adjustment([adjustLine($this->bread->id, 'add', '6')], 'correction');

        saveAdjustment($form)->assertRedirect();
        saveAdjustment($form)->assertRedirect(route('business.stock.adjustments.show', $form['id']));

        inBusiness($this->business);
        expect(StockAdjustment::query()->count())->toBe(1)
            ->and(breadLevel())->toBe('6.000')
            ->and(AuditLogEntry::query()->where('action', 'stock.adjusted')->count())->toBe(1);
    });

    it('keeps an unknown cost unknown', function () {
        $free = stockItem($this->business, 'Sample', 'SMP');

        saveAdjustment(adjustment([adjustLine($free->id, 'add', '1')], 'correction'))->assertRedirect();

        inBusiness($this->business);
        expect(StockAdjustmentLine::query()->sole()->unit_cost_minor)->toBeNull();
    });

    it('is audited without amounts (LPV-03)', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'remove', '1'), adjustLine($this->sugar->id, 'remove', '0.5')], 'theft'));

        $entry = audited($this->business, 'stock.adjusted');

        expect($entry->after)->toEqual(['shop' => 'Main shop', 'reason' => 'theft', 'lines' => 2])
            ->and($entry->actor_user_id)->toBe($this->owner->id);
    });
});

describe('what is refused', function () {
    it('only takes stock out for a loss', function (string $reason) {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], $reason))->assertSessionHasErrors('lines.0.mode');
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '1')], $reason))->assertSessionHasErrors('lines.0.mode');
    })->with(['damaged', 'expired', 'theft', 'own_use']);

    it('never sets a count for "other"', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '1')], 'other', ['note' => 'Found in the back']))->assertSessionHasErrors('lines.0.mode');
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'other', ['note' => 'Found in the back']))->assertSessionHasNoErrors();
    });

    it('needs a note for "other"', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'other'))->assertSessionHasErrors('note');
    });

    it('needs a known reason', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'magic'))->assertSessionHasErrors('reason');
    });

    it('needs a quantity that fits the unit', function (string $variant, string $mode, string $quantity) {
        saveAdjustment(adjustment([adjustLine($this->{$variant}->id, $mode, $quantity)], 'correction'))->assertSessionHasErrors('lines.0.quantity');
    })->with([
        'a fraction of an item sold each' => ['bread', 'add', '1.5'],
        'nothing to remove' => ['bread', 'remove', '0'],
        'below zero' => ['bread', 'add', '-2'],
        'four decimals' => ['sugar', 'add', '1.2345'],
        'not a number' => ['sugar', 'add', 'lots'],
        'a count below zero' => ['bread', 'set', '-1'],
    ]);

    it('takes weighed stock to three decimals and a count of zero', function () {
        saveAdjustment(adjustment([adjustLine($this->sugar->id, 'add', '1.255'), adjustLine($this->bread->id, 'set', '0')], 'correction'))->assertSessionHasNoErrors();

        expect(levelOf($this->business, $this->shop->id, $this->sugar->id))->toBe('1.255');
    });

    it('refuses an item that is archived, not tracked or unknown', function () {
        $archived = stockItem($this->business, 'Old', 'OLD', variant: ['archived_at' => now()]);
        $service = stockItem($this->business, 'Haircut', 'CUT', variant: ['track_stock' => false]);

        saveAdjustment(adjustment([adjustLine($archived->id, 'add', '1')], 'correction'))->assertSessionHasErrors('lines.0.variant_id');
        saveAdjustment(adjustment([adjustLine($service->id, 'add', '1')], 'correction'))->assertSessionHasErrors('lines.0.variant_id');
        saveAdjustment(adjustment([adjustLine((string) Str::uuid7(), 'add', '1')], 'correction'))->assertSessionHasErrors('lines.0.variant_id');

        inBusiness($this->business);
        expect(StockAdjustment::query()->count())->toBe(0);
    });

    it('refuses another business\'s item', function () {
        $other = createBusiness('Other', 'OTH1');
        $theirs = stockItem($other, 'Their bread', 'TBR');

        saveAdjustment(adjustment([adjustLine($theirs->id, 'add', '1')], 'correction'))->assertSessionHasErrors('lines.0.variant_id');
    });

    it('refuses the same item twice, no lines, and more than 200 lines', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1'), adjustLine($this->bread->id, 'add', '2')], 'correction'))->assertSessionHasErrors('lines.1.variant_id');
        saveAdjustment(adjustment([], 'correction'))->assertSessionHasErrors('lines');
        saveAdjustment(adjustment(array_fill(0, 201, adjustLine($this->bread->id, 'add', '1')), 'correction'))->assertSessionHasErrors('lines');
    });

    it('refuses an archived shop or another business\'s shop', function () {
        $closed = inBusiness($this->business, fn () => Store::query()->forceCreate(['name' => 'Closed', 'code' => 'CLS1', 'archived_at' => now()]));
        $other = firstShop(createBusiness('Other', 'OTH1'));

        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction', ['store_id' => $closed->id]))->assertSessionHasErrors('store_id');
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction', ['store_id' => $other->id]))->assertSessionHasErrors('store_id');
    });
});

describe('the review before saving', function () {
    it('shows each line\'s level now and after, with its value for people who see costs', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '10')]));

        $this->post(route('business.stock.adjustments.preview'), adjustment([
            adjustLine($this->bread->id, 'remove', '3'),
            adjustLine($this->sugar->id, 'set', '1.5'),
        ], 'correction'))
            ->assertRedirect()
            ->assertInertiaFlash('adjustment_preview.lines.0', [
                'variant_id' => $this->bread->id,
                'name' => 'Bread',
                'sku' => 'BRD',
                'unit' => 'each',
                'now' => '10',
                'change' => '-3',
                'after' => '7',
                'value' => '-4.50',
            ])
            ->assertInertiaFlash('adjustment_preview.lines.1.change', '1.5')
            ->assertInertiaFlash('adjustment_preview.lines.1.value', '3.00')
            ->assertInertiaFlash('adjustment_preview.value', '-1.50')
            ->assertInertiaFlash('adjustment_preview.uncosted', 0);

        // The review saves nothing.
        expect(breadLevel())->toBe('10.000');
    });

    it('leaves values out for people who may not see costs', function () {
        $clerk = stockPerson($this->business, [Permission::AdjustStock]);

        $this->actingAs($clerk)
            ->post(route('business.stock.adjustments.preview'), adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'))
            ->assertInertiaFlash('adjustment_preview.lines.0.value', null)
            ->assertInertiaFlash('adjustment_preview.value', null);
    });
});

describe('who may adjust stock (EMP-05)', function () {
    it('lets a manager adjust', function () {
        $manager = User::factory()->create();
        addMember($this->business, $manager, SystemRole::Manager);

        $this->actingAs($manager)->get(route('business.stock.adjustments.create'))->assertOk();
        $this->actingAs($manager)->post(route('business.stock.adjustments.store'), adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'))->assertRedirect();
    });

    it('lets someone who manages products see stock but not adjust it', function () {
        $clerk = stockPerson($this->business, [Permission::ManageCatalogue]);

        $this->actingAs($clerk)->get(route('business.stock.index'))->assertOk();
        $this->actingAs($clerk)->get(route('business.stock.adjustments.index'))->assertOk();
        $this->actingAs($clerk)->get(route('business.stock.adjustments.create'))->assertForbidden();
        $this->actingAs($clerk)->post(route('business.stock.adjustments.store'), adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'))->assertForbidden();
        $this->actingAs($clerk)->post(route('business.stock.adjustments.preview'), adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'))->assertForbidden();
    });

    it('keeps out someone with no stock or product permission', function () {
        $person = stockPerson($this->business, [Permission::ManageEmployees]);

        $this->actingAs($person)->get(route('business.stock.index'))->assertForbidden();
        $this->actingAs($person)->get(route('business.stock.adjustments.index'))->assertForbidden();
    });

    it('needs the Inventory module', function () {
        $plan = plan('shop');
        $plan->forceFill(['modules' => ['core', 'selling']])->save();
        setLicence($this->business, ['plan_id' => $plan->id]);

        $this->get(route('business.stock.index'))->assertForbidden();
        $this->post(route('business.stock.adjustments.store'), adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'))->assertForbidden();
    });

    it('is read-only while the licence is suspended', function () {
        setLicence($this->business, ['suspended_at' => now()]);

        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'));

        expect(breadLevel())->toBeNull();
    });
});

describe('the adjustments pages', function () {
    it('lists adjustments newest first, filtered by shop and reason', function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '10')]));
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'remove', '1'), adjustLine($this->sugar->id, 'remove', '0.5')], 'expired'));

        $this->get(route('business.stock.adjustments.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/adjustments/index')
            ->has('adjustments', 2)
            ->where('adjustments.0.reason', 'expired')
            ->where('adjustments.0.lines', 2)
            ->where('adjustments.0.shop', 'Main shop')
            ->where('adjustments.0.by', 'Tendai Moyo')
            ->where('adjustments.0.value', '-2.50')
            ->where('pagination.total', 2));

        $this->get(route('business.stock.adjustments.index', ['reason' => 'opening']))->assertInertia(fn (Assert $page) => $page
            ->has('adjustments', 1)
            ->where('adjustments.0.reason', 'opening')
            ->where('filters.reason', 'opening'));
    });

    it('shows one adjustment\'s lines', function () {
        $form = adjustment([adjustLine($this->bread->id, 'set', '10')], 'opening', ['note' => 'First count']);
        saveAdjustment($form);

        $this->get(route('business.stock.adjustments.show', $form['id']))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/adjustments/show')
            ->where('adjustment.note', 'First count')
            ->where('adjustment.reason', 'opening')
            ->where('adjustment.lines.0.name', 'Bread')
            ->where('adjustment.lines.0.change', '10')
            ->where('adjustment.lines.0.counted', '10')
            ->where('adjustment.lines.0.value', '15.00')
            ->where('adjustment.value', '15.00'));
    });

    it('does not show another business\'s adjustment', function () {
        $other = createBusiness('Other', 'OTH1');
        $id = inBusiness($other, fn () => StockAdjustment::query()->create([
            'store_id' => firstShop($other)->id, 'reason' => 'opening', 'occurred_at' => now(),
        ])->id);

        $this->get(route('business.stock.adjustments.show', $id))->assertNotFound();
    });

    it('offers the active shops and the reasons on the form', function () {
        $this->get(route('business.stock.adjustments.create'))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/adjustments/create')
            ->where('shops.0.id', $this->shop->id)
            ->where('reasons.0.value', 'opening')
            ->where('reasons.1.modes', ['remove'])
            ->where('reasons.6.needs_note', true));
    });

    it('finds items to adjust by name, SKU or barcode, with their level in the shop', function () {
        stockItem($this->business, 'Brown bread', 'BRB', barcode: '6001234567890');
        stockItem($this->business, 'Bread service', 'BSV', variant: ['track_stock' => false]);
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'set', '7')]));

        $found = $this->getJson(route('business.stock.lookup', ['q' => 'bread', 'store_id' => $this->shop->id]))->assertOk()->json('items');

        expect(array_column($found, 'name'))->toBe(['Bread', 'Brown bread'])
            ->and($found[0]['level'])->toBe('7')
            ->and($found[1]['level'])->toBe('0');

        expect($this->getJson(route('business.stock.lookup', ['q' => '6001234567890', 'store_id' => $this->shop->id]))->json('items.0.sku'))->toBe('BRB');
    });
});

it('never changes or deletes an adjustment', function (string $table) {
    saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'));

    inBusiness($this->business, function () use ($table) {
        expect(fn () => DB::transaction(fn () => DB::update("update {$table} set business_id = business_id")))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete("delete from {$table}")))->toThrow(QueryException::class, 'append-only');
    });
})->with(['stock_adjustments', 'stock_adjustment_lines']);

describe('tenant isolation', function () {
    beforeEach(function () {
        saveAdjustment(adjustment([adjustLine($this->bread->id, 'add', '1')], 'correction'));
        $this->b = createBusiness('Shop B', 'BYO1');
        inBusiness($this->b);
    });

    it('hides another business\'s adjustments', function (string $table) {
        expect(count(DB::select("select id from {$table} where business_id = ?", [$this->business->id])))->toBe(0);
    })->with(['stock_adjustments', 'stock_adjustment_lines']);

    it('refuses to write an adjustment for another business, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            "insert into stock_adjustments (id, business_id, store_id, reason, occurred_at) values (gen_random_uuid(), ?, ?, 'theft', now())",
            [$this->business->id, $this->shop->id],
        ));
    })->throws(QueryException::class, 'row-level security');
});
