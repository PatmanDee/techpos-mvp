<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleChangePart;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\SaleLineKind;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
| Spec 9.3, ADR 0004, ADR 0006, ADR 0012: devices upload their writes in
| order. Every item is idempotent; append-only tables take PUT only; a
| completed sale is never refused, but the server recomputes it with the
| money kernel and flags any difference (LPV-07).
*/

/**
 * Registers a device for a business and returns [device, token].
 *
 * @return array{0: Device, 1: string}
 */
function syncDevice(Business $business, string $code = 'POS1'): array
{
    return inBusiness($business, function () use ($code) {
        $owner = Membership::query()->with('user')->oldest()->firstOrFail();
        $device = Device::query()->create([
            'store_id' => Store::query()->firstOrFail()->id,
            'code' => $code,
            'name' => 'Test phone',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'registered_by_user_id' => $owner->user_id,
        ]);
        $token = $device->createToken('pos-device', ['device']);
        DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['business_id' => $device->business_id]);

        return [$device, $token->plainTextToken];
    });
}

/**
 * Spec acceptance (a): cart USD 9.50, paid with a USD 10 note, change of
 * USD 0.50 given as ZWG 20.00 at 1 USD = 40 ZWG. VAT-inclusive at 15.5%.
 *
 * @return list<array<string, mixed>>
 */
function saleItems(array $sale = [], array $line = [], array $tender = [], array $change = [], ?string $saleId = null): array
{
    $saleId ??= (string) Str::uuid7();
    $at = '2026-11-27T10:15:00+02:00';

    $item = fn (string $table, array $data) => [
        'op' => 'PUT',
        'table' => $table,
        'id' => $data['id'],
        'data' => $data,
        'idempotency_key' => "{$table}:{$data['id']}",
        'device_ts' => $at,
    ];

    return [
        $item('sales', array_merge([
            'id' => $saleId,
            'receipt_number' => 'HRE1-POS1-000001',
            'cashier_membership_id' => test()->ownerMembership->id,
            'currency' => 'USD',
            'base_currency' => 'USD',
            'rate' => '1',
            'prices_include_tax' => true,
            'subtotal_minor' => 950,
            'discount_minor' => 0,
            'cart_discount_minor' => 0,
            'tax_minor' => 127,
            'total_minor' => 950,
            'rounding_minor' => 0,
        ], $sale)),
        $item('sale_lines', array_merge([
            'id' => (string) Str::uuid7(),
            'sale_id' => $saleId,
            'position' => 1,
            'name' => 'Bread',
            'unit_price_minor' => 950,
            'quantity' => '1',
            'tax_category' => 'standard',
            'tax_rate' => '15.5',
            'discount_minor' => 0,
            'cart_discount_minor' => 0,
            'amount_minor' => 950,
            'tax_minor' => 127,
            'total_minor' => 950,
        ], $line)),
        $item('sale_tenders', array_merge([
            'id' => (string) Str::uuid7(),
            'sale_id' => $saleId,
            'position' => 1,
            'kind' => 'cash',
            'method' => 'cash',
            'currency' => 'USD',
            'amount_minor' => 1000,
            'rate' => '1',
            'in_sale_currency_minor' => 1000,
            'fee_minor' => null,
        ], $tender)),
        $item('sale_change_parts', array_merge([
            'id' => (string) Str::uuid7(),
            'sale_id' => $saleId,
            'position' => 1,
            'kind' => 'cash',
            'currency' => 'ZWG',
            'amount_minor' => 2000,
            'rate' => '40',
            'in_sale_currency_minor' => 50,
        ], $change)),
    ];
}

function upload(array $items, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    app(TenantContext::class)->forget();

    return test()->withToken($token ?? test()->token)->postJson('/api/v1/sync/upload', ['items' => $items]);
}

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    app(TenantContext::class)->forget();
});

it('stores a split-currency sale and acknowledges every item', function () {
    $items = saleItems();

    upload($items)
        ->assertOk()
        ->assertExactJson([
            'acked' => array_column($items, 'id'),
            'flagged' => [],
        ]);

    inBusiness($this->business);
    $sale = Sale::query()->sole();

    expect($sale)
        ->id->toBe($items[0]['id'])
        ->receipt_number->toBe('HRE1-POS1-000001')
        ->device_id->toBe($this->device->id)
        ->store_id->toBe($this->device->store_id)
        ->total_minor->toBe(950)
        ->device_created_at->toIso8601String()->toBe('2026-11-27T08:15:00+00:00')
        ->server_received_at->not->toBeNull()
        ->and(SaleLine::query()->sole())->quantity->toBe('1.000')->tax_rate->toBe('15.5000')
        ->and(SaleTender::query()->sole())->amount_minor->toBe(1000)->rate->toBe('1.000000')
        ->and(SaleChangePart::query()->sole())->currency->toBe('ZWG')->amount_minor->toBe(2000)->in_sale_currency_minor->toBe(50)
        ->and(SaleFlag::query()->count())->toBe(0);
});

it('returns the original result for a repeated upload and stores nothing twice', function () {
    $items = saleItems();

    $first = upload($items)->assertOk()->json();
    $second = upload($items)->assertOk()->json();

    expect($second)->toBe($first);

    inBusiness($this->business);
    expect(Sale::query()->count())->toBe(1)
        ->and(SaleLine::query()->count())->toBe(1)
        ->and(SyncUploadItem::query()->count())->toBe(4);
});

it('accepts the sale\'s rows in any order within one upload', function () {
    upload(array_reverse(saleItems()))->assertOk()->assertJsonPath('flagged', []);

    inBusiness($this->business);
    expect(SaleTender::query()->count())->toBe(1);
});

it('keeps a sale whose numbers do not add up, and flags it for the owner (LPV-07)', function (array $sale, array $line, array $tender, array $reasons) {
    $items = saleItems($sale, $line, $tender);

    upload($items)
        ->assertOk()
        ->assertJsonPath('acked', array_column($items, 'id'))
        ->assertJsonPath('flagged', array_map(fn ($r) => ['id' => $items[0]['id'], 'reason' => $r], $reasons));

    inBusiness($this->business);
    $flags = SaleFlag::query()->orderBy('reason')->get();

    expect(Sale::query()->count())->toBe(1)
        ->and($flags->map(fn ($f) => $f->reason->value)->sort()->values()->all())->toBe(collect($reasons)->sort()->values()->all())
        ->and($flags->pluck('sale_id')->unique()->all())->toBe([$items[0]['id']])
        ->and($flags->first()->details)->toBeArray()->not->toBeEmpty();
})->with([
    'stored total differs from the lines' => [['total_minor' => 900], [], [], ['totals_mismatch', 'unbalanced']],
    'line tax is wrong' => [[], ['tax_minor' => 100], [], ['totals_mismatch']],
    'tender converted at the wrong amount' => [[], [], ['currency' => 'ZAR', 'rate' => '25', 'amount_minor' => 20000, 'in_sale_currency_minor' => 1000], ['conversion_mismatch']],
    'tenders do not balance the sale' => [[], [], ['amount_minor' => 900, 'in_sale_currency_minor' => 900], ['unbalanced']],
]);

it('accepts the shop rates the device used, in any currency mix', function () {
    // Spec acceptance (c): USD 12.00 paid USD 10 cash + R40 cash at 1 USD = 20 ZAR.
    $saleId = (string) Str::uuid7();
    [$sale, $line, $usd] = saleItems(
        ['subtotal_minor' => 1200, 'tax_minor' => 161, 'total_minor' => 1200],
        ['unit_price_minor' => 1200, 'amount_minor' => 1200, 'tax_minor' => 161, 'total_minor' => 1200],
        saleId: $saleId,
    );
    $zar = saleItems(saleId: $saleId, tender: ['position' => 2, 'currency' => 'ZAR', 'rate' => '20', 'amount_minor' => 4000, 'in_sale_currency_minor' => 200])[2];

    upload([$sale, $line, $usd, $zar])->assertOk()->assertJsonPath('flagged', []);
});

/**
 * USD 10.00 + 15.5% VAT = 11.55, paid by EcoCash with a 3% surcharge of
 * USD 0.35, which is VAT-inclusive whatever the business's setting.
 *
 * @return list<array<string, mixed>>
 */
function surchargedSale(array $surchargeLine = [], array $tender = []): array
{
    $saleId = (string) Str::uuid7();
    [$sale, $line, $ecocash] = saleItems(
        ['prices_include_tax' => false, 'subtotal_minor' => 1035, 'tax_minor' => 160, 'total_minor' => 1190],
        ['unit_price_minor' => 1000, 'amount_minor' => 1000, 'tax_minor' => 155, 'total_minor' => 1155],
        array_merge(['kind' => 'electronic', 'method' => 'ecocash', 'amount_minor' => 1190, 'in_sale_currency_minor' => 1190, 'reference' => 'MP261127.1015.A00001'], $tender),
        saleId: $saleId,
    );
    $surcharge = saleItems(saleId: $saleId, line: array_merge([
        'position' => 2, 'item_id' => null, 'name' => 'EcoCash surcharge',
        'unit_price_minor' => 35, 'amount_minor' => 35, 'tax_minor' => 5, 'total_minor' => 35,
    ], $surchargeLine))[1];

    return [$sale, $line, $surcharge, $ecocash];
}

it('stores a method surcharge as its own tax-inclusive line, even when prices exclude tax (CUR-09, ADR 0009)', function () {
    $methodId = (string) Str::uuid7();

    upload(surchargedSale(['price_includes_tax' => true], ['payment_method_id' => $methodId, 'fee_minor' => 24]))
        ->assertOk()
        ->assertJsonPath('flagged', []);

    inBusiness($this->business);

    expect(SaleLine::query()->where('position', 2)->sole())->price_includes_tax->toBeTrue()
        ->and(SaleLine::query()->where('position', 1)->sole())->price_includes_tax->toBeNull()
        ->and(SaleTender::query()->sole())->payment_method_id->toBe($methodId)->fee_minor->toBe(24);
});

it('flags a surcharge line not marked tax-inclusive when prices exclude tax', function () {
    upload(surchargedSale())->assertOk()->assertJsonPath('flagged.0.reason', 'totals_mismatch');
});

it('flags a sale uploaded without any lines', function () {
    $items = saleItems();
    unset($items[1]);

    upload(array_values($items))->assertOk()->assertJsonPath('flagged.0.reason', 'no_lines');
});

it('flags a currency the business has not enabled, but keeps the sale', function () {
    $items = saleItems(change: ['currency' => 'BWP', 'rate' => '13.5', 'amount_minor' => 675, 'in_sale_currency_minor' => 50]);

    upload($items)->assertOk()->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'currency_not_enabled']]);
});

it('flags a cashier who does not belong to the business', function () {
    $items = saleItems(['cashier_membership_id' => (string) Str::uuid7()]);

    upload($items)->assertOk()->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'unknown_cashier']]);

    inBusiness($this->business);
    expect(Sale::query()->sole()->cashier_membership_id)->toBeNull();
});

it('flags a receipt number that was already used', function () {
    upload(saleItems())->assertOk();
    $again = saleItems();

    upload($again)->assertOk()->assertJsonPath('flagged', [['id' => $again[0]['id'], 'reason' => 'duplicate_receipt_number']]);

    inBusiness($this->business);
    expect(Sale::query()->count())->toBe(2);
});

it('refuses PATCH and DELETE on append-only tables, keeping the item for support', function (string $op) {
    $items = saleItems();
    upload($items)->assertOk();

    $edit = ['op' => $op, 'table' => 'sales', 'id' => $items[0]['id'], 'data' => ['total_minor' => 1], 'idempotency_key' => "edit-{$op}", 'device_ts' => '2026-11-27T10:20:00+02:00'];

    upload([$edit])->assertOk()->assertExactJson([
        'acked' => [],
        'flagged' => [['id' => $items[0]['id'], 'reason' => 'append_only']],
    ]);

    inBusiness($this->business);
    expect(Sale::query()->sole()->total_minor)->toBe(950)
        ->and(SyncUploadItem::query()->where('idempotency_key', "edit-{$op}")->sole())
        ->status->toBe('refused')
        ->reason->toBe('append_only')
        ->payload->toMatchArray(['data' => ['total_minor' => 1]]);
})->with(['PATCH', 'DELETE']);

it('refuses tables it does not sync and malformed rows, without losing them', function (array $item, string $reason) {
    upload([$item])->assertOk()->assertJsonPath('flagged.0.reason', $reason);

    inBusiness($this->business);
    expect(SyncUploadItem::query()->sole()->status)->toBe('refused');
})->with([
    'unknown table' => [['op' => 'PUT', 'table' => 'users', 'id' => '0193a5b0-0000-7000-8000-000000000001', 'data' => ['name' => 'x'], 'idempotency_key' => 'k1', 'device_ts' => '2026-11-27T10:00:00Z'], 'unknown_table'],
    'money as a float' => [['op' => 'PUT', 'table' => 'sales', 'id' => '0193a5b0-0000-7000-8000-000000000002', 'data' => ['total_minor' => 9.5], 'idempotency_key' => 'k2', 'device_ts' => '2026-11-27T10:00:00Z'], 'invalid'],
    'not an id' => [['op' => 'PUT', 'table' => 'sales', 'id' => 'sale-1', 'data' => [], 'idempotency_key' => 'k3', 'device_ts' => '2026-11-27T10:00:00Z'], 'invalid'],
    'no device time' => [['op' => 'PUT', 'table' => 'sales', 'id' => '0193a5b0-0000-7000-8000-000000000004', 'data' => [], 'idempotency_key' => 'k4'], 'invalid'],
]);

it('refuses a sale line whose sale is unknown', function () {
    $items = saleItems();

    upload([$items[1]])->assertOk()->assertJsonPath('flagged', [['id' => $items[1]['id'], 'reason' => 'unknown_sale']]);
});

it('refuses a row id that already exists under another key', function () {
    $items = saleItems();
    upload($items)->assertOk();

    $items[0]['idempotency_key'] = 'another-key';

    upload([$items[0]])->assertOk()->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'duplicate_id']]);
});

it('takes the business, store and device from the token, never from the data', function () {
    $other = createBusiness('Shop B', 'BYO1');
    $otherStore = inBusiness($other, fn () => Store::query()->sole());
    app(TenantContext::class)->forget();

    upload(saleItems(['business_id' => $other->id, 'store_id' => $otherStore->id, 'device_id' => (string) Str::uuid7()]))->assertOk();

    expect(inBusiness($other, fn () => Sale::query()->count()))->toBe(0)
        ->and(inBusiness($this->business, fn () => Sale::query()->sole()))
        ->business_id->toBe($this->business->id)
        ->store_id->toBe($this->device->store_id)
        ->device_id->toBe($this->device->id);
});

it('cannot attach rows to another business\'s sale', function () {
    $other = createBusiness('Shop B', 'BYO1');
    [, $otherToken] = syncDevice($other);
    $otherItems = saleItems(['cashier_membership_id' => null]);
    upload($otherItems, $otherToken)->assertOk();

    $line = saleItems(saleId: $otherItems[0]['id'])[1];

    upload([$line])->assertOk()->assertJsonPath('flagged', [['id' => $line['id'], 'reason' => 'unknown_sale']]);

    expect(inBusiness($other, fn () => SaleLine::query()->count()))->toBe(1);
});

it('does not see another business\'s idempotency keys', function () {
    $other = createBusiness('Shop B', 'BYO1');
    [, $otherToken] = syncDevice($other);
    $items = saleItems(['cashier_membership_id' => null]);

    upload($items, $otherToken)->assertOk();

    // Same keys from another business are new items there, not replays.
    $mine = saleItems(saleId: (string) Str::uuid7());
    foreach ($mine as $i => $item) {
        $mine[$i]['idempotency_key'] = $items[$i]['idempotency_key'];
    }

    upload($mine)->assertOk()->assertJsonPath('acked', array_column($mine, 'id'));
});

it('needs an active device token', function () {
    $this->postJson('/api/v1/sync/upload', ['items' => saleItems()])->assertUnauthorized();
});

it('refuses an empty or oversized batch', function (int $count) {
    upload(array_fill(0, $count, saleItems()[0]))->assertUnprocessable();
})->with([0, 501]);

it('keeps the sale tables append-only in the database', function (string $table) {
    // An unknown cashier gives the sale a flag, so every table has a row.
    upload(saleItems(['cashier_membership_id' => (string) Str::uuid7()]))->assertOk();
    inBusiness($this->business);

    DB::transaction(fn () => DB::statement("delete from {$table}"));
})->with(['sales', 'sale_lines', 'sale_tenders', 'sale_change_parts', 'sale_flags', 'sync_upload_items'])
    ->throws(QueryException::class, 'append-only');

it('refuses updates through the models', function () {
    upload(saleItems())->assertOk();
    inBusiness($this->business);

    Sale::query()->sole()->update(['total_minor' => 1]);
})->throws(LogicException::class);

/*
| ADR 0016: suspension stops downloads (the sync token is refused) but
| never rejects a sale. Uploads are still stored; a sale the device made
| after the suspension began is flagged for the operator and the owner.
*/
describe('when the business is suspended', function () {
    beforeEach(function () {
        // Suspended since 2026-11-08 00:00 in Harare.
        setLicence($this->business, ['starts_on' => '2026-10-01', 'ends_on' => '2026-10-31', 'grace_days' => 7]);
        $this->travelTo(new DateTimeImmutable('2026-11-28 09:00', new DateTimeZone('Africa/Harare')));
    });

    it('stores a sale made before the suspension without a flag', function () {
        $items = array_map(fn (array $item) => [...$item, 'device_ts' => '2026-11-07T21:30:00+02:00'], saleItems());

        upload($items)->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(Sale::query()->count())->toBe(1);
    });

    it('stores a sale made after it, and flags it', function () {
        $items = saleItems();

        upload($items)
            ->assertOk()
            ->assertJsonPath('acked', array_column($items, 'id'))
            ->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'licence_suspended']]);

        inBusiness($this->business);
        expect(Sale::query()->count())->toBe(1)
            ->and(SaleFlag::query()->sole()->details)->toBe(['suspended_since' => '2026-11-08T00:00:00+02:00']);
    });
});

/*
| Till slice 3 (ADR 0025, ADR 0009): adjustment lines, line and cart
| discounts, price overrides and who approved them.
*/

/**
 * USD 10.00 of bread with USD 1.00 off (10%), VAT-inclusive at 15.5%, paid
 * with a USD 10 note and USD 1.00 change given as ZWG 40.00.
 *
 * @return list<array<string, mixed>>
 */
function discountedSale(array $sale = [], array $line = []): array
{
    return saleItems(
        array_merge(['subtotal_minor' => 1000, 'discount_minor' => 100, 'tax_minor' => 121, 'total_minor' => 900], $sale),
        array_merge(['unit_price_minor' => 1000, 'amount_minor' => 900, 'tax_minor' => 121, 'total_minor' => 900], $line),
        change: ['amount_minor' => 4000, 'in_sale_currency_minor' => 100],
    );
}

/** A line discount of 10%. */
function lineDiscount(array $line = [], array $sale = []): array
{
    return discountedSale($sale, array_merge(['discount_minor' => 100], $line));
}

/** A cart discount of 10%. */
function cartDiscount(array $sale = []): array
{
    return discountedSale(array_merge(['cart_discount_minor' => 100], $sale), ['cart_discount_minor' => 100]);
}

it('gives a method surcharge line no share of the cart discount (ADR 0025)', function (?string $kind, array $flagged) {
    $saleId = (string) Str::uuid7();
    [$sale, $line, $tender] = saleItems(
        ['subtotal_minor' => 1030, 'discount_minor' => 100, 'cart_discount_minor' => 100, 'tax_minor' => 125, 'total_minor' => 930],
        ['unit_price_minor' => 1000, 'cart_discount_minor' => 100, 'amount_minor' => 900, 'tax_minor' => 121, 'total_minor' => 900],
        ['kind' => 'electronic', 'method' => 'ecocash', 'amount_minor' => 930, 'in_sale_currency_minor' => 930, 'reference' => 'MP261127.1015.A00002'],
        saleId: $saleId,
    );
    $surcharge = saleItems(saleId: $saleId, line: [
        'position' => 2, 'name' => 'EcoCash surcharge', 'kind' => $kind, 'price_includes_tax' => true,
        'unit_price_minor' => 30, 'amount_minor' => 30, 'tax_minor' => 4, 'total_minor' => 30,
    ])[1];

    upload([$sale, $line, $surcharge, $tender])->assertOk()
        ->assertJsonPath('flagged', array_map(fn ($r) => ['id' => $saleId, 'reason' => $r], $flagged));
})->with([
    'marked as a surcharge' => ['surcharge', []],
    'unmarked: shared as an item would be' => [null, ['totals_mismatch']],
]);

it('stores a method discount as a negative tax-inclusive line (CUR-09, ADR 0025)', function () {
    $saleId = (string) Str::uuid7();
    [$sale, $line, $tender] = saleItems(
        ['subtotal_minor' => 950, 'tax_minor' => 127, 'total_minor' => 950],
        ['unit_price_minor' => 1000, 'amount_minor' => 1000, 'tax_minor' => 134, 'total_minor' => 1000],
        ['kind' => 'electronic', 'method' => 'ecocash', 'amount_minor' => 950, 'in_sale_currency_minor' => 950, 'reference' => 'MP261127.1015.A00003'],
        saleId: $saleId,
    );
    $discount = saleItems(saleId: $saleId, line: [
        'position' => 2, 'name' => 'EcoCash discount', 'kind' => 'method_discount', 'price_includes_tax' => true,
        'unit_price_minor' => -50, 'amount_minor' => -50, 'tax_minor' => -7, 'total_minor' => -50,
    ])[1];

    upload([$sale, $line, $discount, $tender])->assertOk()->assertJsonPath('flagged', []);

    inBusiness($this->business);

    expect(SaleLine::query()->where('position', 2)->sole())
        ->kind->toBe(SaleLineKind::MethodDiscount)
        ->unit_price_minor->toBe(-50);
});

it('refuses a line kind the server does not know', function () {
    $items = saleItems(line: ['kind' => 'gift']);

    upload($items)->assertOk()->assertJsonFragment(['id' => $items[1]['id'], 'reason' => 'invalid']);
});

it('keeps the note, the till price before an override and who approved it, and audits the override (POS-10)', function () {
    $items = saleItems(line: ['note' => 'Dented tin', 'list_price_minor' => 1200, 'approved_by_membership_id' => $this->ownerMembership->id]);

    upload($items)->assertOk()->assertJsonPath('flagged', []);

    inBusiness($this->business);
    $line = SaleLine::query()->sole();
    $entry = audited($this->business, 'sale.price_overridden');

    expect($line)->note->toBe('Dented tin')->list_price_minor->toBe(1200)
        ->approved_by_membership_id->toBe($this->ownerMembership->id)
        ->and($entry->subject_id)->toBe($line->id)
        ->and($entry->after)->toMatchArray([
            'receipt' => 'HRE1-POS1-000001', 'item' => 'Bread', 'from' => 'USD 12.00', 'to' => 'USD 9.50',
        ]);
});

describe('a cashier with a 5% discount limit and no price override', function () {
    beforeEach(function () {
        $this->cashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
        $this->otherCashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
        $this->asCashier = ['cashier_membership_id' => $this->cashier->id];
    });

    it('needs an approver for a discount above the limit, an override or another price level', function (Closure $items, array $flagged) {
        $upload = $items($this);

        upload($upload)->assertOk()
            ->assertJsonPath('flagged', array_map(fn ($r) => ['id' => $upload[0]['id'], 'reason' => $r], $flagged));
    })->with([
        'line discount within the limit' => [fn ($t) => saleItems($t->asCashier + ['subtotal_minor' => 1000, 'discount_minor' => 50], ['unit_price_minor' => 1000, 'discount_minor' => 50]), []],
        'line discount above it' => [fn ($t) => lineDiscount([], $t->asCashier), ['approval_missing']],
        'line discount approved by the owner' => [fn ($t) => lineDiscount(['approved_by_membership_id' => $t->ownerMembership->id], $t->asCashier), []],
        'approved by someone who may not approve' => [fn ($t) => lineDiscount(['approved_by_membership_id' => $t->otherCashier->id], $t->asCashier), ['approval_missing']],
        'cart discount above it' => [fn ($t) => cartDiscount($t->asCashier), ['approval_missing']],
        'cart discount approved' => [fn ($t) => cartDiscount($t->asCashier + ['cart_discount_approved_by_membership_id' => $t->ownerMembership->id]), []],
        'price override' => [fn ($t) => saleItems($t->asCashier, ['list_price_minor' => 1200]), ['approval_missing']],
        'price override approved' => [fn ($t) => saleItems($t->asCashier, ['list_price_minor' => 1200, 'approved_by_membership_id' => $t->ownerMembership->id]), []],
        'wholesale prices' => [fn ($t) => saleItems($t->asCashier + ['price_level_id' => levelId($t->business, 'wholesale')]), ['approval_missing']],
        'wholesale approved' => [fn ($t) => saleItems($t->asCashier + ['price_level_id' => levelId($t->business, 'wholesale'), 'price_level_approved_by_membership_id' => $t->ownerMembership->id]), []],
        'retail prices' => [fn ($t) => saleItems($t->asCashier + ['price_level_id' => levelId($t->business, 'retail')]), []],
    ]);

    it('audits each approval with the receipt and who gave it', function () {
        upload(lineDiscount(['approved_by_membership_id' => $this->ownerMembership->id], $this->asCashier))->assertOk();
        upload(cartDiscount($this->asCashier + [
            'receipt_number' => 'HRE1-POS1-000002',
            'cart_discount_approved_by_membership_id' => $this->ownerMembership->id,
        ]))->assertOk();

        $owner = $this->ownerMembership->display_name;

        expect(audited($this->business, 'sale.discount_approved')->after)
            ->toMatchArray(['receipt' => 'HRE1-POS1-000001', 'item' => 'Bread', 'discount' => 'USD 1.00', 'approver' => $owner])
            ->and(audited($this->business, 'sale.cart_discount_approved')->after)
            ->toMatchArray(['receipt' => 'HRE1-POS1-000002', 'discount' => 'USD 1.00', 'approver' => $owner]);
    });
});

function levelId(Business $business, string $key): string
{
    return inBusiness($business, fn () => PriceLevel::query()->where('key', $key)->sole()->id);
}

/*
| PAY-10, ADR 0019, ADR 0025: an electronic tender carries the EcoCash
| transaction ID, the card slip or approval code, or the transfer reference
| when the method's settings ask for one. A missing one flags the sale for
| the owner; the sale is never refused (ADR 0006).
*/
/**
 * USD 9.50 paid in full by one electronic tender, no change.
 *
 * @return list<array<string, mixed>>
 */
function paidBy(array $tender): array
{
    [$sale, $line, $paid] = saleItems(tender: array_merge([
        'kind' => 'electronic', 'method' => 'ecocash', 'amount_minor' => 950, 'in_sale_currency_minor' => 950,
    ], $tender));

    return [$sale, $line, $paid];
}

function innBucks(Business $business, bool $needsReference): string
{
    return inBusiness($business, fn () => PaymentMethod::query()->create([
        'name' => 'InnBucks', 'enabled' => true, 'currencies' => ['USD'], 'needs_reference' => $needsReference, 'position' => 9,
    ])->id);
}

describe('tender references (PAY-10)', function () {
    it('stores the reference on the tender', function () {
        upload(paidBy(['reference' => 'MP261127.1015.A12345']))->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(SaleTender::query()->sole()->reference)->toBe('MP261127.1015.A12345');
    });

    it('flags a sale whose electronic tender lacks a reference its method needs, and keeps it', function (Closure $tender) {
        $items = paidBy($tender($this));

        upload($items)->assertOk()
            ->assertJsonPath('acked', array_column($items, 'id'))
            ->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'reference_missing']]);

        inBusiness($this->business);
        expect(Sale::query()->count())->toBe(1)
            ->and(SaleTender::query()->count())->toBe(1)
            ->and(SaleFlag::query()->sole()->details)->toBe(['tenders' => [$items[2]['id'] => $items[2]['data']['method']]]);
    })->with([
        'EcoCash, no reference sent (an older app)' => [fn () => []],
        'EcoCash, null' => [fn () => ['reference' => null]],
        'EcoCash, only spaces' => [fn () => ['reference' => '   ']],
        'card' => [fn () => ['method' => 'card']],
        'bank transfer' => [fn () => ['method' => 'bank_transfer', 'reference' => '']],
        'the business\'s own method that needs one' => [fn ($t) => ['method' => 'custom', 'payment_method_id' => innBucks($t->business, true)]],
    ]);

    it('does not ask for a reference the method does not need', function (Closure $tender, Closure $setUp) {
        $setUp($this);

        upload(paidBy($tender($this)))->assertOk()->assertJsonPath('flagged', []);
    })->with([
        'cash' => [fn () => ['kind' => 'cash', 'method' => 'cash'], fn () => null],
        'EcoCash with references turned off' => [fn () => [], fn ($t) => inBusiness($t->business, fn () => PaymentMethod::query()->where('key', 'ecocash')->update(['needs_reference' => false]))],
        'the business\'s own method without references' => [fn ($t) => ['method' => 'custom', 'payment_method_id' => innBucks($t->business, false)], fn () => null],
        'a method the server does not know' => [fn () => ['method' => 'custom', 'payment_method_id' => (string) Str::uuid7()], fn () => null],
    ]);

    it('finds the method by its id before its key', function () {
        inBusiness($this->business, fn () => PaymentMethod::query()->where('key', 'card')->update(['needs_reference' => false]));
        $card = inBusiness($this->business, fn () => PaymentMethod::query()->where('key', 'card')->sole()->id);

        upload(paidBy(['method' => 'ecocash', 'payment_method_id' => $card]))->assertOk()->assertJsonPath('flagged', []);
    });

    it('takes a reference of up to 64 characters', function () {
        upload(paidBy(['reference' => str_repeat('A', 64)]))->assertOk()->assertJsonPath('flagged', []);

        $tooLong = paidBy(['reference' => str_repeat('A', 65)]);
        upload($tooLong)->assertOk()->assertJsonFragment(['id' => $tooLong[2]['id'], 'reason' => 'invalid']);
    });
});
