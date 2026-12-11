<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Cash\Models\CashMovement;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundLine;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\ReversalFlag;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Features\RefundToWallet;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 5 slice 1, ADR 0026 (RET-01 to RET-06, ADR 0002, ADR 0004, ADR 0006):
| refunds and voids arrive through sync upload like sales. They are never
| refused for what they say; the server recomputes them with the money
| kernel and flags what it finds. A refund or void may arrive before its
| sale. Stock and cash movements are written by the server, once each.
*/

const SALE_AT = '2026-11-27T10:15:00+02:00';

/**
 * A refund's items as a till uploads them: the refund, its lines and its
 * payouts. Defaults refund one of the two loaves sold by soldItems(),
 * USD 4.75 with VAT 0.64 (127 / 2 = 63.5, half up), paid back as a USD 5
 * note (rounding -0.25).
 *
 * @param  list<array<string, mixed>>|null  $lines
 * @param  list<array<string, mixed>>|null  $payouts
 * @return list<array<string, mixed>>
 */
function refundItems(array $refund = [], ?array $lines = null, ?array $payouts = null, string $at = '2026-11-27T11:00:00+02:00'): array
{
    $refundId = $refund['id'] ?? (string) Str::uuid7();
    $item = fn (string $table, array $data) => [
        'op' => 'PUT',
        'table' => $table,
        'id' => $data['id'],
        'data' => $data,
        'idempotency_key' => "{$table}:{$data['id']}",
        'device_ts' => $at,
    ];

    $lines ??= [[]];
    $payouts ??= [[]];

    return [
        $item('refunds', array_merge([
            'id' => $refundId,
            'sale_id' => test()->saleId,
            'receipt_number' => 'HRE1-POS1-000002',
            'cashier_membership_id' => test()->ownerMembership->id,
            'approved_by_membership_id' => null,
            'currency' => 'USD',
            'base_currency' => 'USD',
            'rate' => '1',
            'total_minor' => 475,
            'tax_minor' => 64,
            'rounding_minor' => -25,
            'reason' => 'Stale',
        ], $refund)),
        ...array_map(fn (array $line, int $i) => $item('refund_lines', array_merge([
            'id' => (string) Str::uuid7(),
            'refund_id' => $refundId,
            'position' => $i + 1,
            'sale_line_id' => test()->saleLineId,
            'item_id' => test()->variantId,
            'name' => 'Bread',
            'quantity' => '1',
            'total_minor' => 475,
            'tax_minor' => 64,
            'restock' => true,
        ], $line)), $lines, array_keys($lines)),
        ...array_map(fn (array $payout, int $i) => $item('refund_payouts', array_merge([
            'id' => (string) Str::uuid7(),
            'refund_id' => $refundId,
            'position' => $i + 1,
            'kind' => 'cash',
            'method' => null,
            'currency' => 'USD',
            'amount_minor' => 500,
            'rate' => '1',
            'in_sale_currency_minor' => 500,
        ], $payout)), $payouts, array_keys($payouts)),
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function voidItems(array $void = [], string $at = '2026-11-27T12:00:00+02:00'): array
{
    $id = $void['id'] ?? (string) Str::uuid7();

    return [[
        'op' => 'PUT',
        'table' => 'sale_voids',
        'id' => $id,
        'data' => array_merge([
            'id' => $id,
            'sale_id' => test()->saleId,
            'cashier_membership_id' => test()->ownerMembership->id,
            'approved_by_membership_id' => test()->ownerMembership->id,
            'reason' => 'Rang up the wrong items',
        ], $void),
        'idempotency_key' => "sale_voids:{$id}",
        'device_ts' => $at,
    ]];
}

/**
 * Two loaves at USD 4.75 (VAT-inclusive 15.5%), paid USD 10 cash, change
 * ZWG 20.00 at 40: the sale of SyncUploadTest with a quantity of 2.
 *
 * @return list<array<string, mixed>>
 */
function soldItems(): array
{
    return saleItems(
        line: ['id' => test()->saleLineId, 'item_id' => test()->variantId, 'quantity' => '2', 'unit_price_minor' => 475],
        saleId: test()->saleId,
    );
}

/**
 * @return list<string>
 */
function reversalFlags(string $subjectId): array
{
    return ReversalFlag::query()->where('subject_id', $subjectId)->orderBy('created_at')->get()
        ->map(fn (ReversalFlag $flag): string => $flag->reason->value)->sort()->values()->all();
}

/**
 * @return array<string, string>
 */
function stockBy(string $sourceType): array
{
    return StockMovement::query()->where('source_type', $sourceType)->get()
        ->mapWithKeys(fn (StockMovement $m): array => [$m->variant_id => $m->quantity])->all();
}

/**
 * @return array<string, int>
 */
function cashBy(string $sourceType): array
{
    return CashMovement::query()->where('source_type', $sourceType)->orderBy('currency')->get()
        ->mapWithKeys(fn (CashMovement $m): array => [$m->currency => $m->amount_minor])->all();
}

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    app(TenantContext::class)->forget();

    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->variantId = (string) Str::uuid7();
});

describe('a refund', function () {
    beforeEach(fn () => upload(soldItems())->assertOk()->assertJsonPath('flagged', []));

    it('is stored with its lines and payouts and acknowledged (RET-01, RET-02)', function () {
        $items = refundItems();

        upload($items)->assertOk()->assertExactJson(['acked' => array_column($items, 'id'), 'flagged' => []]);

        inBusiness($this->business);
        $refund = Refund::query()->sole();

        expect($refund)
            ->sale_id->toBe($this->saleId)
            ->device_id->toBe($this->device->id)
            ->store_id->toBe($this->device->store_id)
            ->total_minor->toBe(475)
            ->rounding_minor->toBe(-25)
            ->device_created_at->toIso8601String()->toBe('2026-11-27T09:00:00+00:00')
            ->and(RefundLine::query()->sole())->quantity->toBe('1.000')->restock->toBeTrue()
            ->and(RefundPayout::query()->sole())->kind->value->toBe('cash')->amount_minor->toBe(500)
            ->and(ReversalFlag::query()->count())->toBe(0);
    });

    it('puts the goods back in stock and takes the cash out of the drawer, once (RET-05)', function () {
        $items = refundItems();
        upload($items)->assertOk();
        upload($items)->assertOk();

        inBusiness($this->business);
        expect(stockBy('sale'))->toBe([$this->variantId => '-2.000'])
            ->and(cashBy('sale'))->toBe(['USD' => 1000, 'ZWG' => -2000])
            ->and(stockBy('refund'))->toBe([$this->variantId => '1.000'])
            ->and(cashBy('refund'))->toBe(['USD' => -500])
            ->and(Refund::query()->count())->toBe(1)
            ->and(CashMovement::query()->where('source_type', 'refund')->sole()->device_id)->toBe($this->device->id);
    });

    it('leaves a damaged item out of stock (RET-05)', function () {
        upload(refundItems(lines: [['restock' => false]]))->assertOk();

        inBusiness($this->business);
        expect(stockBy('refund'))->toBe([]);
    });

    it('moves a pack as its factor in units', function () {
        $packSaleId = (string) Str::uuid7();
        $packLineId = (string) Str::uuid7();
        $pack = (string) Str::uuid7();
        upload(saleItems(
            sale: ['receipt_number' => 'HRE1-POS1-000009'],
            line: ['id' => $packLineId, 'item_id' => $this->variantId, 'pack_id' => $pack, 'pack_factor' => '6', 'quantity' => '2', 'unit_price_minor' => 475],
            saleId: $packSaleId,
        ))->assertOk();
        upload(refundItems(['sale_id' => $packSaleId], lines: [['sale_line_id' => $packLineId, 'pack_id' => $pack, 'pack_factor' => '6']]))->assertOk();

        inBusiness($this->business);
        expect(StockMovement::query()->where('source_id', $packSaleId)->sole()->quantity)->toBe('-12.000')
            ->and(stockBy('refund'))->toBe([$this->variantId => '6.000']);
    });

    it('writes the refund to the audit log', function () {
        $items = refundItems();
        upload($items)->assertOk();

        $entry = audited($this->business, 'refund.created');

        expect($entry->subject_id)->toBe($items[0]['id'])
            ->and($entry->after)->toMatchArray(['receipt' => 'HRE1-POS1-000002', 'sale_receipt' => 'HRE1-POS1-000001', 'total' => 'USD 4.75'])
            ->and($entry->device_id)->toBe($this->device->id);
    });

    it('keeps a refund whose numbers do not add up, and flags it (LPV-07)', function (array $refund, array $line, array $payout, array $reasons) {
        $items = refundItems($refund, [$line], [$payout]);

        upload($items)->assertOk()->assertJsonPath('acked', array_column($items, 'id'));

        inBusiness($this->business);
        expect(reversalFlags($items[0]['id']))->toBe($reasons)
            ->and(Refund::query()->count())->toBe(1);
    })->with([
        'line total' => [['total_minor' => 476, 'rounding_minor' => -24], ['total_minor' => 476], [], ['totals_mismatch']],
        'refund tax' => [['tax_minor' => 63], [], [], ['totals_mismatch']],
        'a payout converted wrongly' => [[], [], ['currency' => 'ZWG', 'amount_minor' => 20000, 'rate' => '40', 'in_sale_currency_minor' => 400], ['conversion_mismatch', 'unbalanced']],
        'a rate other than the sale\'s' => [['rounding_minor' => 0], [], ['currency' => 'ZWG', 'amount_minor' => 17100, 'rate' => '36', 'in_sale_currency_minor' => 475], ['conversion_mismatch']],
        'payouts short' => [['rounding_minor' => 0], [], [], ['unbalanced']],
        'another currency' => [['currency' => 'ZWG', 'rate' => '40'], [], [], ['not_the_sale_terms']],
    ]);

    it('pays back in a currency the sale did not use at the rate the till recorded', function () {
        // The sale used USD and ZWG; ZAR at today's 18.25 is accepted as recorded (RET-03).
        $items = refundItems(['rounding_minor' => 0], payouts: [['currency' => 'ZAR', 'amount_minor' => 8669, 'rate' => '18.25', 'in_sale_currency_minor' => 475]]);

        upload($items)->assertOk()->assertJsonPath('flagged', []);
    });

    it('flags an electronic payout without the reference its method needs (PAY-10)', function () {
        $ecocash = inBusiness($this->business, fn () => DB::table('payment_methods')->where('key', 'ecocash')->value('id'));
        app(TenantContext::class)->forget();
        $items = refundItems(['rounding_minor' => 0], payouts: [['kind' => 'electronic', 'method' => 'ecocash', 'payment_method_id' => $ecocash, 'amount_minor' => 475, 'in_sale_currency_minor' => 475]]);

        upload($items)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($items[0]['id']))->toBe(['reference_missing']);
    });

    it('flags a refund to store credit while refunds to the wallet are off', function () {
        $items = refundItems(['rounding_minor' => 0], payouts: [['kind' => 'wallet', 'amount_minor' => 475, 'in_sale_currency_minor' => 475]]);

        upload($items)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($items[0]['id']))->toBe(['wallet_not_enabled']);
    });

    it('takes a refund to store credit once the wallet flag is on, and leaves the drawer alone', function () {
        Feature::for($this->business)->activate(RefundToWallet::class);
        $items = refundItems(['rounding_minor' => 0], payouts: [['kind' => 'wallet', 'amount_minor' => 475, 'in_sale_currency_minor' => 475]]);

        upload($items)->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(cashBy('refund'))->toBe([]);
    });

    it('needs a manager above the cashier\'s refund limit (RET-06)', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        app(TenantContext::class)->forget();

        $alone = refundItems(['cashier_membership_id' => $cashier->id]);
        upload($alone)->assertOk();

        // The second loaf takes the VAT that is left: 127 - 64 = 63.
        $approved = refundItems([
            'cashier_membership_id' => $cashier->id,
            'approved_by_membership_id' => $this->ownerMembership->id,
            'receipt_number' => 'HRE1-POS1-000003',
            'tax_minor' => 63,
        ], [['tax_minor' => 63]]);
        upload($approved)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($alone[0]['id']))->toBe(['approval_missing'])
            ->and(reversalFlags($approved[0]['id']))->toBe([])
            ->and(audited($this->business, 'refund.approved')->after)->toMatchArray(['approver' => $this->ownerMembership->display_name]);
    });

    it('flags the later of two refunds that together give back more than was sold, keeping both', function () {
        $first = refundItems(['total_minor' => 950, 'tax_minor' => 127, 'rounding_minor' => -50], [['quantity' => '2', 'total_minor' => 950, 'tax_minor' => 127]], [['amount_minor' => 1000, 'in_sale_currency_minor' => 1000]]);
        $second = refundItems(['receipt_number' => 'HRE1-POS2-000001'], at: '2026-11-27T10:59:00+02:00');

        upload($first)->assertOk()->assertJsonPath('flagged', []);
        upload($second, $this->otherToken)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($second[0]['id']))->toBe(['over_refunded'])
            ->and(Refund::query()->count())->toBe(2)
            ->and(stockBy('refund'))->not->toBeEmpty();
    });

    it('accepts the refund\'s rows in any order within one upload', function () {
        upload(array_reverse(refundItems()))->assertOk()->assertJsonPath('flagged', []);
    });

    it('refuses a refund line whose refund it does not have', function () {
        $line = refundItems()[1];

        upload([$line])->assertOk()->assertJsonPath('flagged.0.reason', 'unknown_refund');
    });

    it('refuses to change a refund', function () {
        $items = refundItems();
        upload($items)->assertOk();
        $patch = array_merge($items[0], ['op' => 'PATCH', 'idempotency_key' => 'patch-1']);

        upload([$patch])->assertOk()->assertJsonPath('flagged.0.reason', 'append_only');
    });
});

describe('a refund that arrives before its sale', function () {
    it('is stored and flagged, with its stock and cash moved from its own lines', function () {
        $items = refundItems();

        upload($items)->assertOk()->assertJsonPath('acked', array_column($items, 'id'));

        inBusiness($this->business);
        expect(reversalFlags($items[0]['id']))->toBe(['original_missing'])
            ->and(stockBy('refund'))->toBe([$this->variantId => '1.000'])
            ->and(cashBy('refund'))->toBe(['USD' => -500]);
    });

    it('is checked when the sale arrives, and the finding is added', function () {
        $good = refundItems();
        $wrong = refundItems(['tax_minor' => 60, 'receipt_number' => 'HRE1-POS1-000003']);
        upload([...$good, ...$wrong])->assertOk();

        upload(soldItems())->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(reversalFlags($good[0]['id']))->toBe(['original_arrived', 'original_missing'])
            ->and(reversalFlags($wrong[0]['id']))->toBe(['original_arrived', 'original_missing', 'totals_mismatch'])
            ->and(stockBy('sale'))->toBe([$this->variantId => '-2.000']);
    });
});

describe('a void', function () {
    beforeEach(fn () => upload(soldItems())->assertOk());

    it('reverses the sale\'s stock and cash exactly and is audited (RET-06, ADR 0004)', function () {
        $items = voidItems();

        upload($items)->assertOk()->assertExactJson(['acked' => [$items[0]['id']], 'flagged' => []]);
        upload($items)->assertOk();

        inBusiness($this->business);
        expect(SaleVoid::query()->sole())->sale_id->toBe($this->saleId)->device_id->toBe($this->device->id)
            ->and(stockBy('void'))->toBe([$this->variantId => '2.000'])
            ->and(cashBy('void'))->toBe(['USD' => -1000, 'ZWG' => 2000])
            ->and(audited($this->business, 'sale.voided')->after)->toMatchArray(['receipt' => 'HRE1-POS1-000001', 'total' => 'USD 9.50']);
    });

    it('is flagged when something is wrong, and kept', function (array $void, ?string $token, string $at, array $reasons) {
        $items = voidItems($void, $at);

        upload($items, $token === null ? null : test()->{$token})->assertOk()->assertJsonPath('acked', [$items[0]['id']]);

        inBusiness($this->business);
        expect(reversalFlags($items[0]['id']))->toBe($reasons);
    })->with([
        'no approver' => [['approved_by_membership_id' => null], null, '2026-11-27T12:00:00+02:00', ['approval_missing']],
        'another till' => [[], 'otherToken', '2026-11-27T12:00:00+02:00', ['void_outside_window']],
        'the next day in Harare' => [[], null, '2026-11-28T00:05:00+02:00', ['void_outside_window']],
    ]);

    it('counts the day in Harare time, not UTC', function () {
        // 23:30 in Harare on the sale's day is 21:30 UTC: still the same day.
        upload(voidItems(at: '2026-11-27T21:30:00Z'))->assertOk()->assertJsonPath('flagged', []);
    });

    it('needs an approver who may void', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        app(TenantContext::class)->forget();

        $items = voidItems(['approved_by_membership_id' => $cashier->id]);
        upload($items)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($items[0]['id']))->toBe(['approval_missing']);
    });

    it('flags a second void and moves nothing twice', function () {
        upload(voidItems())->assertOk();
        $again = voidItems();
        upload($again)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($again[0]['id']))->toBe(['already_voided'])
            ->and(StockMovement::query()->where('source_type', 'void')->count())->toBe(1);
    });

    it('flags a void of a sale that has a refund, and a refund of a voided sale', function () {
        upload(refundItems())->assertOk();
        $void = voidItems();
        upload($void)->assertOk();
        $refund = refundItems(['receipt_number' => 'HRE1-POS1-000004', 'tax_minor' => 63], [['tax_minor' => 63]]);
        upload($refund)->assertOk();

        inBusiness($this->business);
        expect(reversalFlags($void[0]['id']))->toBe(['void_after_refund'])
            ->and(reversalFlags($refund[0]['id']))->toBe(['refund_of_voided_sale']);
    });
});

it('stores a void that arrives before its sale and reverses the sale when it comes', function () {
    $void = voidItems();
    upload($void)->assertOk();

    inBusiness($this->business);
    expect(reversalFlags($void[0]['id']))->toBe(['original_missing'])
        ->and(stockBy('void'))->toBe([]);
    app(TenantContext::class)->forget();

    upload(soldItems())->assertOk();

    inBusiness($this->business);
    expect(reversalFlags($void[0]['id']))->toBe(['original_arrived', 'original_missing'])
        ->and(stockBy('sale'))->toBe([$this->variantId => '-2.000'])
        ->and(stockBy('void'))->toBe([$this->variantId => '2.000'])
        ->and(cashBy('void'))->toBe(['USD' => -1000, 'ZWG' => 2000]);
});

it('tells the till whether refunds to the wallet are on', function () {
    $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

    $show()->assertJsonPath('features.refund_to_wallet', false);

    app('auth')->forgetGuards();
    Feature::for($this->business)->activate(RefundToWallet::class);

    $show()->assertJsonPath('features.refund_to_wallet', true);
});

describe('tenant isolation', function () {
    beforeEach(function () {
        upload(soldItems())->assertOk();
        upload([...refundItems(), ...voidItems()])->assertOk();
        $this->b = createBusiness('Shop B', 'BYO1');
        inBusiness($this->b);
    });

    it('hides another business\'s refunds, voids, flags and movements', function (string $table) {
        expect(count(DB::select("select id from {$table} where business_id = ?", [$this->business->id])))->toBe(0);
    })->with(['refunds', 'refund_lines', 'refund_payouts', 'sale_voids', 'reversal_flags', 'stock_movements', 'cash_movements']);

    it('refuses to write a movement for another business, even with raw SQL', function () {
        $store = inBusiness($this->business, fn () => Store::query()->firstOrFail()->id);
        inBusiness($this->b);

        DB::transaction(fn () => DB::insert(
            "insert into stock_movements (id, business_id, store_id, variant_id, quantity, reason, source_type, source_id, source_line_id, occurred_at) values (gen_random_uuid(), ?, ?, gen_random_uuid(), 1, 'sale', 'sale', gen_random_uuid(), gen_random_uuid(), now())",
            [$this->business->id, $store],
        ));
    })->throws(QueryException::class, 'row-level security');
});

it('never changes or deletes a refund, void or movement', function (string $table) {
    upload(soldItems())->assertOk();
    upload([...refundItems(), ...voidItems()])->assertOk();

    inBusiness($this->business, function () use ($table) {
        expect(fn () => DB::transaction(fn () => DB::update("update {$table} set business_id = business_id")))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete("delete from {$table}")))->toThrow(QueryException::class, 'append-only');
    });
})->with(['refunds', 'refund_lines', 'refund_payouts', 'sale_voids', 'stock_movements', 'cash_movements']);

it('records every refund and void item it was sent', function () {
    upload(soldItems())->assertOk();
    upload([...refundItems(), ...voidItems()])->assertOk();

    inBusiness($this->business);
    expect(SyncUploadItem::query()->whereIn('table_name', ['refunds', 'refund_lines', 'refund_payouts', 'sale_voids'])->count())->toBe(4)
        ->and(AuditLogEntry::query()->where('action', 'sale.voided')->count())->toBe(1);
});

describe('the cost on movements (INV-07, ADR 0028)', function () {
    beforeEach(function () {
        $this->variantId = stockItem($this->business, 'Bread', 'BRD', costMinor: 150)->id;
    });

    it('records the item\'s cost when a sale, refund or void arrives, for the cost of goods sold', function () {
        upload(soldItems())->assertOk();
        upload(refundItems())->assertOk();

        inBusiness($this->business);
        expect(StockMovement::query()->where('source_type', 'sale')->sole()->unit_cost_minor)->toBe(150)
            ->and(StockMovement::query()->where('source_type', 'refund')->sole()->unit_cost_minor)->toBe(150);
    });

    it('records the cost on a void too', function () {
        upload(soldItems())->assertOk();
        upload(voidItems())->assertOk();

        inBusiness($this->business);
        expect(StockMovement::query()->where('source_type', 'void')->sole()->unit_cost_minor)->toBe(150);
    });
});

it('records no cost for an item whose cost is not known', function () {
    upload(soldItems())->assertOk();

    inBusiness($this->business);
    expect(StockMovement::query()->where('source_type', 'sale')->sole()->unit_cost_minor)->toBeNull();
});
