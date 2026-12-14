<?php

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Sales\Models\ReversalFlag;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
| Helpers for sync upload tests (spec 9.3, ADR 0012): a registered device,
| a sale's items as a till uploads them, and the upload call.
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
 * @return list<string>
 */
function reversalFlags(string $subjectId): array
{
    return ReversalFlag::query()->where('subject_id', $subjectId)->orderBy('created_at')->get()
        ->map(fn (ReversalFlag $flag): string => $flag->reason->value)->sort()->values()->all();
}
