<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockAdjustmentFlag;
use App\Domain\Stock\Models\StockAdjustmentLine;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Stage 5 slice 2b, ADR 0027 part 8 (INV-03, EMP-05, LPV-03, ADR 0006): a
| till adjusts stock offline (add or remove only) and the adjustment comes
| in through sync upload. It is written through AdjustStock and the stock
| ledger with the device and the approver, idempotent by the till's id,
| dated when it happened, and flagged, never refused, when something does
| not match.
*/

/**
 * An adjustment as a till uploads it: the adjustment and its lines, in one
 * transaction. Defaults: the owner writes off 2 loaves as damaged.
 *
 * @param  array<string, mixed>  $adjustment
 * @param  list<array<string, mixed>>|null  $lines
 * @return list<array<string, mixed>>
 */
function tillAdjustment(array $adjustment = [], ?array $lines = null, string $at = '2026-12-11T09:30:00+02:00'): array
{
    $id = $adjustment['id'] ?? (string) Str::uuid7();
    $item = fn (string $table, array $data) => [
        'op' => 'PUT',
        'table' => $table,
        'id' => $data['id'],
        'data' => $data,
        'idempotency_key' => "{$table}:{$data['id']}:PUT:1",
        'device_ts' => $at,
    ];

    $lines ??= [[]];

    return [
        $item('stock_adjustments', array_merge([
            'id' => $id,
            'reason' => 'damaged',
            'note' => null,
            'membership_id' => test()->ownerMembership->id,
            'approved_by_membership_id' => null,
        ], $adjustment)),
        ...array_map(fn (array $line, int $i) => $item('stock_adjustment_lines', array_merge([
            'id' => (string) Str::uuid7(),
            'adjustment_id' => $id,
            'position' => $i + 1,
            'variant_id' => test()->bread->id,
            'quantity' => '-2',
        ], $line)), $lines, array_keys($lines)),
    ];
}

/**
 * @return list<string>
 */
function adjustmentFlags(string $adjustmentId): array
{
    return inBusiness(test()->business, fn () => StockAdjustmentFlag::query()->where('adjustment_id', $adjustmentId)->get()
        ->map(fn (StockAdjustmentFlag $flag): string => $flag->reason->value)->sort()->values()->all());
}

function tillBreadLevel(): ?string
{
    return levelOf(test()->business, test()->shop->id, test()->bread->id);
}

/**
 * A member with a system role, for who adjusts and who approves.
 */
function memberAs(SystemRole $role, string $name): Membership
{
    $membership = addMember(test()->business, User::factory()->create(['name' => $name]), $role);
    app(TenantContext::class)->forget();

    return $membership;
}

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->shop = firstShop($this->business);
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150);
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', costMinor: 200, variant: ['unit' => 'kg']);
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    app(TenantContext::class)->forget();
});

describe('an adjustment from a till', function () {
    it('is written through the ledger with the till, the person and the device time (INV-03)', function () {
        $items = tillAdjustment();

        upload($items)->assertOk()->assertExactJson(['acked' => array_column($items, 'id'), 'flagged' => []]);

        inBusiness($this->business);
        $adjustment = StockAdjustment::query()->sole();
        $line = StockAdjustmentLine::query()->sole();
        $movement = StockMovement::query()->sole();

        expect($adjustment)
            ->id->toBe($items[0]['id'])
            ->store_id->toBe($this->device->store_id)
            ->device_id->toBe($this->device->id)
            ->membership_id->toBe($this->ownerMembership->id)
            ->approved_by_membership_id->toBeNull()
            ->reason->value->toBe('damaged')
            ->occurred_at->toIso8601String()->toBe('2026-12-11T07:30:00+00:00')
            ->and($line)
            ->id->toBe($items[1]['id'])
            ->quantity->toBe('-2.000')
            ->counted_quantity->toBeNull()
            ->unit_cost_minor->toBe(150)
            ->and($movement)
            ->source_type->toBe('adjustment')
            ->source_id->toBe($adjustment->id)
            ->source_line_id->toBe($line->id)
            ->reason->toBe('damaged')
            ->membership_id->toBe($this->ownerMembership->id)
            ->occurred_at->toIso8601String()->toBe('2026-12-11T07:30:00+00:00')
            ->and(tillBreadLevel())->toBe('-2.000')
            ->and(adjustmentFlags($adjustment->id))->toBe([]);
    });

    it('adds stock for a correction', function () {
        upload(tillAdjustment(['reason' => 'correction'], [['quantity' => '5']]))->assertOk()->assertJsonPath('flagged', []);

        expect(tillBreadLevel())->toBe('5.000');
    });

    it('takes a fraction of an item sold by weight', function () {
        upload(tillAdjustment(['reason' => 'own_use'], [['variant_id' => $this->sugar->id, 'quantity' => '-0.25']]))->assertOk()->assertJsonPath('flagged', []);

        expect(levelOf($this->business, $this->shop->id, $this->sugar->id))->toBe('-0.250');
    });

    it('writes one stock.adjusted audit entry naming the till and the approver (LPV-03)', function () {
        $manager = memberAs(SystemRole::Manager, 'Rudo Banda');
        $cashier = memberAs(SystemRole::Cashier, 'Farai Dube');

        upload(tillAdjustment(['membership_id' => $cashier->id, 'approved_by_membership_id' => $manager->id]))->assertOk();

        $entry = audited($this->business, 'stock.adjusted');
        expect($entry->device_id)->toBe($this->device->id)
            ->and($entry->after)->toMatchArray([
                'shop' => $this->shop->name,
                'reason' => 'damaged',
                'lines' => 1,
                'till' => 'Test phone',
                'approver' => 'Rudo Banda',
            ])
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'stock.adjusted')->count()))->toBe(1);
    });

    it('saves nothing twice when the till sends it again (ADR 0006)', function () {
        $items = tillAdjustment();

        upload($items)->assertOk();
        upload($items)->assertOk()->assertJsonPath('acked', array_column($items, 'id'));

        inBusiness($this->business);
        expect(StockAdjustment::query()->count())->toBe(1)
            ->and(StockMovement::query()->count())->toBe(1)
            ->and(tillBreadLevel())->toBe('-2.000')
            ->and(AuditLogEntry::query()->where('action', 'stock.adjusted')->count())->toBe(1);
    });

    it('refuses the same id under a new key without moving stock again', function () {
        $items = tillAdjustment();
        upload($items)->assertOk();

        $again = array_map(fn (array $item) => [...$item, 'idempotency_key' => $item['idempotency_key'].':retry'], $items);

        upload($again)->assertOk()->assertJsonPath('flagged.0.reason', 'duplicate_id');

        expect(tillBreadLevel())->toBe('-2.000');
    });

    it('refuses a line whose adjustment is not in the upload as a client defect', function () {
        $items = tillAdjustment();

        upload([$items[1]])->assertOk()->assertJsonPath('flagged', [['id' => $items[1]['id'], 'reason' => 'unknown_adjustment']]);

        inBusiness($this->business);
        expect(StockAdjustmentLine::query()->count())->toBe(0)
            ->and(SyncUploadItem::query()->sole()->status)->toBe(SyncUploadItem::REFUSED);
    });

    it('never takes a count from a till: "set to" stays in the back office', function () {
        upload(tillAdjustment(['reason' => 'correction'], [['quantity' => '-1', 'counted_quantity' => '40']]))->assertOk();

        inBusiness($this->business);
        expect(StockAdjustmentLine::query()->sole())->counted_quantity->toBeNull()->quantity->toBe('-1.000');
    });

    it('refuses a reason the server does not know', function () {
        $items = tillAdjustment(['reason' => 'gift']);

        upload($items)->assertOk()->assertJsonPath('flagged.0', ['id' => $items[0]['id'], 'reason' => 'invalid']);

        inBusiness($this->business);
        expect(StockAdjustment::query()->count())->toBe(0)->and(StockMovement::query()->count())->toBe(0);
    });

    it('refuses a JSON float as a quantity (ADR 0002)', function () {
        $items = tillAdjustment(lines: [['quantity' => -2.5]]);

        upload($items)->assertOk()->assertJsonFragment(['id' => $items[1]['id'], 'reason' => 'invalid']);
    });
});

describe('who may adjust (EMP-05)', function () {
    it('lets someone with stock.adjust adjust alone', function () {
        $manager = memberAs(SystemRole::Manager, 'Rudo Banda');
        $items = tillAdjustment(['membership_id' => $manager->id]);

        upload($items)->assertOk()->assertJsonPath('flagged', []);
    });

    it('accepts a cashier with a manager\'s approval', function () {
        $manager = memberAs(SystemRole::Manager, 'Rudo Banda');
        $cashier = memberAs(SystemRole::Cashier, 'Farai Dube');
        $items = tillAdjustment(['membership_id' => $cashier->id, 'approved_by_membership_id' => $manager->id]);

        upload($items)->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(StockAdjustment::query()->sole()->approved_by_membership_id)->toBe($manager->id);
    });

    it('flags a cashier\'s adjustment without an approver, and still moves the stock', function () {
        $cashier = memberAs(SystemRole::Cashier, 'Farai Dube');
        $items = tillAdjustment(['membership_id' => $cashier->id]);

        upload($items)->assertOk()->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'approval_missing']]);

        expect(tillBreadLevel())->toBe('-2.000');
    });

    it('flags an approver who may not approve stock adjustments', function () {
        $clerk = memberAs(SystemRole::StockClerk, 'Tariro Ncube');
        $cashier = memberAs(SystemRole::Cashier, 'Farai Dube');
        $items = tillAdjustment(['membership_id' => $cashier->id, 'approved_by_membership_id' => $clerk->id]);

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['approval_missing']);
    });

    it('flags a person the server does not know and keeps the adjustment', function () {
        $items = tillAdjustment(['membership_id' => (string) Str::uuid7()]);

        upload($items)->assertOk();

        inBusiness($this->business);
        expect(StockAdjustment::query()->sole()->membership_id)->toBeNull()
            ->and(adjustmentFlags($items[0]['id']))->toBe(['approval_missing', 'unknown_person'])
            ->and(tillBreadLevel())->toBe('-2.000');
    });
});

describe('what does not match is flagged, never refused (ADR 0006)', function () {
    it('flags an item archived since the till last synced, and moves the stock', function () {
        inBusiness($this->business, fn () => $this->bread->forceFill(['archived_at' => now()])->save());
        $items = tillAdjustment();

        upload($items)->assertOk()->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'archived_item']]);

        expect(tillBreadLevel())->toBe('-2.000');
    });

    it('flags an item the business does not have, and moves nothing', function () {
        $other = createBusiness('Shop B', 'BYO1');
        $theirs = stockItem($other, 'Their bread', 'TBR');
        $items = tillAdjustment(lines: [['variant_id' => $theirs->id]]);

        upload($items)->assertOk();

        inBusiness($this->business);
        expect(adjustmentFlags($items[0]['id']))->toBe(['unknown_item'])
            ->and(StockAdjustmentLine::query()->sole()->unit_cost_minor)->toBeNull()
            ->and(StockMovement::query()->count())->toBe(0);
    });

    it('flags an item that does not keep stock, and moves nothing', function () {
        $service = stockItem($this->business, 'Delivery', 'DEL', variant: ['track_stock' => false]);
        $items = tillAdjustment(lines: [['variant_id' => $service->id]]);

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['not_tracked'])
            ->and(levelOf($this->business, $this->shop->id, $service->id))->toBeNull();
    });

    it('flags a fraction of an item sold each, and moves it as sent', function () {
        $items = tillAdjustment(lines: [['quantity' => '-1.5']]);

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['invalid_quantity'])
            ->and(tillBreadLevel())->toBe('-1.500');
    });

    it('flags a zero quantity and moves nothing', function () {
        $items = tillAdjustment(lines: [['quantity' => '0']]);

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['invalid_quantity'])
            ->and(tillBreadLevel())->toBeNull();
    });

    it('flags a loss that adds stock, and moves it as sent', function () {
        $items = tillAdjustment(['reason' => 'damaged'], [['quantity' => '3']]);

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['reason_mismatch'])
            ->and(tillBreadLevel())->toBe('3.000');
    });

    it('flags "other" without a note', function () {
        $items = tillAdjustment(['reason' => 'other', 'note' => '  ']);

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['note_missing']);
    });

    it('takes "other" with a note', function () {
        upload(tillAdjustment(['reason' => 'other', 'note' => 'Sample for the rep']))->assertOk()->assertJsonPath('flagged', []);
    });

    it('flags an adjustment from a till whose shop has been archived', function () {
        inBusiness($this->business, function () {
            Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']);
            Store::query()->whereKey($this->shop->id)->update(['archived_at' => now()]);
        });
        $items = tillAdjustment();

        upload($items)->assertOk();

        expect(adjustmentFlags($items[0]['id']))->toBe(['shop_archived'])
            ->and(tillBreadLevel())->toBe('-2.000');
    });

    it('stores each flag once, with the line it is about', function () {
        $items = tillAdjustment(['reason' => 'damaged'], [['quantity' => '3'], ['variant_id' => $this->sugar->id, 'quantity' => '1']]);

        upload($items)->assertOk();

        inBusiness($this->business);
        $flag = StockAdjustmentFlag::query()->sole();
        expect($flag->reason->value)->toBe('reason_mismatch')
            ->and($flag->details['lines'])->toBe([$items[1]['id'], $items[2]['id']]);
    });
});

describe('offline, late and from two tills', function () {
    it('dates an adjustment uploaded days late by when it happened', function () {
        upload(tillAdjustment(at: '2026-12-01T16:00:00+02:00'))->assertOk();

        inBusiness($this->business);
        expect(StockAdjustment::query()->sole()->occurred_at->toIso8601String())->toBe('2026-12-01T14:00:00+00:00')
            ->and(StockMovement::query()->sole()->occurred_at->toIso8601String())->toBe('2026-12-01T14:00:00+00:00');
    });

    it('adds up two tills adjusting the same item: nothing lost, nothing merged', function () {
        upload(tillAdjustment(['reason' => 'opening'], [['quantity' => '10']]))->assertOk();
        upload(tillAdjustment(), $this->otherToken)->assertOk();
        upload(tillAdjustment(['reason' => 'theft'], [['quantity' => '-1']]))->assertOk();

        inBusiness($this->business);
        expect(tillBreadLevel())->toBe('7.000')
            ->and(StockAdjustment::query()->pluck('device_id')->unique()->sort()->values()->all())
            ->toBe(collect([$this->device->id, $this->otherDevice->id])->sort()->values()->all());
    });
});

describe('adjustment flags', function () {
    it('are append-only', function () {
        upload(tillAdjustment(['reason' => 'other']))->assertOk();
        inBusiness($this->business);

        expect(fn () => DB::transaction(fn () => DB::update('update stock_adjustment_flags set reason = reason')))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete('delete from stock_adjustment_flags')))->toThrow(QueryException::class, 'append-only');
    });

    it('are hidden from another business', function () {
        upload(tillAdjustment(['reason' => 'other']))->assertOk();
        $b = createBusiness('Shop B', 'BYO1');
        inBusiness($b);

        expect(count(DB::select('select id from stock_adjustment_flags where business_id = ?', [$this->business->id])))->toBe(0);
    });

    it('cannot be written for another business, even with raw SQL', function () {
        $items = tillAdjustment(['reason' => 'other']);
        upload($items)->assertOk();
        $b = createBusiness('Shop B', 'BYO1');
        inBusiness($b);

        DB::transaction(fn () => DB::insert(
            "insert into stock_adjustment_flags (id, business_id, adjustment_id, reason, details) values (gen_random_uuid(), ?, ?, 'other', '{}')",
            [$this->business->id, $items[0]['id']],
        ));
    })->throws(QueryException::class, 'row-level security');
});

describe('in the back office', function () {
    it('marks a flagged till adjustment on the list and explains it on its page', function () {
        $items = tillAdjustment(['reason' => 'other']);
        upload($items)->assertOk();
        $clean = tillAdjustment(['reason' => 'theft'], [['quantity' => '-1']]);
        upload($clean)->assertOk();
        app(TenantContext::class)->forget();

        $this->actingAs($this->owner)->get(route('business.stock.adjustments.index'))
            ->assertInertia(fn ($page) => $page
                ->where('adjustments.0.id', $clean[0]['id'])
                ->where('adjustments.0.flagged', false)
                ->where('adjustments.1.id', $items[0]['id'])
                ->where('adjustments.1.flagged', true)
                ->where('adjustments.1.via', 'Test phone'));

        $this->get(route('business.stock.adjustments.show', $items[0]['id']))
            ->assertInertia(fn ($page) => $page
                ->where('adjustment.via', 'Test phone')
                ->where('adjustment.flags', [['reason' => 'note_missing', 'label' => '"Other" was chosen without a note.']]));
    });
});
