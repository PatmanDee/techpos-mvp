<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerConsent;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Tenancy\TenantContext;
use App\Features\TillCustomers;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| POS-07, CUS-01, CUS-02, ADR 0031, ADR 0006: a till adds a customer by
| quick-add, with their consent, and attaches them to a sale, offline if
| need be. Tills only add customers and record consent (PUT); they never
| change one. A customer added on two tills with the same phone is kept
| once: the later one is stored without the phone, merged into the first,
| and flagged. A sale is never refused for its customer.
*/

const CUSTOMER_AT = '2026-12-14T10:15:00+02:00';

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    app(TenantContext::class)->forget();
});

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function customerItem(string $table, array $data, string $at = CUSTOMER_AT, string $op = 'PUT'): array
{
    $id = $data['id'] ?? (string) Str::uuid7();
    unset($data['id']);

    return [
        'op' => $op,
        'table' => $table,
        'id' => $id,
        'data' => $data,
        'idempotency_key' => $op === 'PUT' ? "{$table}:{$id}" : "{$table}:{$id}:{$op}",
        'device_ts' => $at,
    ];
}

/**
 * A quick-added customer and their two consents, as the till uploads them.
 *
 * @param  array<string, mixed>  $customer
 * @return list<array<string, mixed>>
 */
function quickAdd(array $customer = [], bool $messages = true, string $at = CUSTOMER_AT): array
{
    $item = customerItem('customers', array_merge([
        'name' => 'Rudo Chikwanha',
        'phone' => '+263772123456',
        'tin' => null,
        'vat_number' => null,
        'created_by_membership_id' => test()->ownerMembership->id,
    ], $customer), $at);
    $consent = fn (string $purpose, bool $granted) => customerItem('customer_consents', [
        'customer_id' => $item['id'],
        'purpose' => $purpose,
        'granted' => $granted,
        'wording' => 'v1',
        'membership_id' => test()->ownerMembership->id,
    ], $at);

    return [$item, $consent('details', true), $consent('messages', $messages)];
}

function tillCustomer(string $id): ?Customer
{
    return inBusiness(test()->business, fn () => Customer::query()->find($id));
}

function customerLevel(string $key): string
{
    return inBusiness(test()->business, fn () => PriceLevel::query()->where('key', $key)->sole()->id);
}

it('stores a customer added at the till with their consent and the sale they bought', function () {
    $added = quickAdd();
    $sale = saleItems(['customer_id' => $added[0]['id']]);

    upload([...$sale, ...$added])->assertOk()->assertJsonPath('flagged', []);

    $customer = tillCustomer($added[0]['id']);
    expect($customer)
        ->name->toBe('Rudo Chikwanha')
        ->phone->toBe('+263772123456')
        ->created_via->toBe('till')
        ->device_id->toBe($this->device->id)
        ->created_by_membership_id->toBe($this->ownerMembership->id)
        ->device_created_at->toIso8601String()->toBe('2026-12-14T08:15:00+00:00')
        ->consents_details->toBeTrue()
        ->consents_messages->toBeTrue()
        ->and(inBusiness($this->business, fn () => Sale::query()->sole()->customer_id))->toBe($customer->id)
        ->and(inBusiness($this->business, fn () => CustomerConsent::query()->where('customer_id', $customer->id)->count()))->toBe(2)
        ->and(audited($this->business, 'customer.created'))->after->toBe(['via' => 'till'])->device_id->toBe($this->device->id);
});

it('stores nothing twice when the till sends the customer again', function () {
    $added = quickAdd();

    $first = upload($added)->assertOk()->json();
    expect(upload($added)->assertOk()->json())->toBe($first)
        ->and(inBusiness($this->business, fn () => [Customer::query()->count(), CustomerConsent::query()->count()]))->toBe([1, 2]);
});

it('never lets a till change a customer', function (string $op) {
    $added = quickAdd();
    upload($added);

    upload([customerItem('customers', ['id' => $added[0]['id'], 'name' => 'Changed'], op: $op)])
        ->assertOk()->assertJsonPath('flagged.0.reason', 'append_only');

    expect(tillCustomer($added[0]['id'])->name)->toBe('Rudo Chikwanha');
})->with(['PATCH', 'DELETE']);

it('refuses a customer with a number that is not a mobile number', function () {
    upload([quickAdd(['phone' => '024 2700 123'])[0]])->assertOk()->assertJsonPath('flagged.0.reason', 'invalid');

    expect(inBusiness($this->business, fn () => Customer::query()->count()))->toBe(0);
});

it('keeps one customer when two tills add the same phone, merging the later one into the first', function () {
    $first = quickAdd(messages: true);
    upload($first)->assertOk();
    $second = quickAdd(['name' => 'Rudo C.'], messages: false, at: '2026-12-14T11:00:00+02:00');
    $sale = saleItems(['customer_id' => $second[0]['id'], 'receipt_number' => 'HRE1-POS1-000002']);

    upload([...$second, ...$sale])->assertOk()
        ->assertJsonPath('flagged', [['id' => $second[0]['id'], 'reason' => 'duplicate_phone']]);

    $merged = tillCustomer($second[0]['id']);
    $kept = tillCustomer($first[0]['id']);

    expect($merged)->phone->toBeNull()->merged_into_id->toBe($kept->id)->name->toBe('Rudo C.')
        ->and($kept)->phone->toBe('+263772123456')->consents_messages->toBeFalse()
        ->and(inBusiness($this->business, fn () => CustomerConsent::query()->where('customer_id', $kept->id)->count()))->toBe(4)
        ->and(inBusiness($this->business, fn () => $kept->ids()))->toBe([$kept->id, $merged->id])
        ->and(audited($this->business, 'customer.merged')->subject_id)->toBe($kept->id);
});

it('merges into an archived customer who has the number', function () {
    $id = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(new CustomerData('Rudo', '+263772123456'), false, null)->id);
    inBusiness($this->business, fn () => app(ManageCustomers::class)->archive(Customer::query()->findOrFail($id)));

    upload(quickAdd())->assertOk()->assertJsonPath('flagged.0.reason', 'duplicate_phone');

    expect(inBusiness($this->business, fn () => Customer::query()->whereNotNull('merged_into_id')->sole()->merged_into_id))->toBe($id);
});

it('keeps a sale whose customer the server does not have, and flags it', function () {
    $sale = saleItems(['customer_id' => (string) Str::uuid7()]);

    upload($sale)->assertOk()->assertJsonPath('flagged', [['id' => $sale[0]['id'], 'reason' => 'customer_missing']]);

    expect(inBusiness($this->business, fn () => Sale::query()->count()))->toBe(1);
});

it('refuses a consent for a customer the server does not have', function () {
    $consent = quickAdd()[1];

    upload([$consent])->assertOk()->assertJsonPath('flagged.0.reason', 'unknown_customer');
});

describe('the customer\'s price level reaches the sale (CUS-04, POS-12)', function () {
    beforeEach(function () {
        $cashier = User::factory()->withTwoFactor()->create();
        $this->cashier = addMember($this->business, $cashier, SystemRole::Cashier);
        $this->group = inBusiness($this->business, fn () => CustomerGroup::query()->create(['name' => 'Builders', 'price_level_id' => customerLevel('wholesale')]));
        app(TenantContext::class)->forget();
    });

    it('needs no approval for the level the customer buys at', function () {
        $id = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(
            new CustomerData('Rudo', '+263772123456', groupId: $this->group->id), false, null,
        )->id);
        $sale = saleItems(['customer_id' => $id, 'cashier_membership_id' => $this->cashier->id, 'price_level_id' => customerLevel('wholesale')]);

        upload($sale)->assertOk()->assertJsonPath('flagged', []);
    });

    it('flags a level the customer does not buy at, when nobody approved it', function () {
        $id = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(new CustomerData('Rudo', '+263772123456'), false, null)->id);
        $sale = saleItems(['customer_id' => $id, 'cashier_membership_id' => $this->cashier->id, 'price_level_id' => customerLevel('wholesale')]);

        upload($sale)->assertOk()->assertJsonPath('flagged', [['id' => $sale[0]['id'], 'reason' => 'approval_missing']]);
    });

    it('takes the level of the customer a merged one went into', function () {
        $id = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(
            new CustomerData('Rudo', '+263772123456', groupId: $this->group->id), false, null,
        )->id);
        $added = quickAdd();
        $sale = saleItems(['customer_id' => $added[0]['id'], 'cashier_membership_id' => $this->cashier->id, 'price_level_id' => customerLevel('wholesale')]);

        upload([...$added, ...$sale])->assertOk()
            ->assertJsonPath('flagged', [['id' => $added[0]['id'], 'reason' => 'duplicate_phone']]);

        expect(inBusiness($this->business, fn () => SaleFlag::query()->count()))->toBe(0)
            ->and(tillCustomer($added[0]['id'])->merged_into_id)->toBe($id);
    });
});

it('keeps customers on the till off until the flag is on (ADR 0031)', function () {
    $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

    $show()->assertJsonPath('features.till_customers', false);

    app('auth')->forgetGuards();
    Feature::for($this->business)->activate(TillCustomers::class);

    $show()->assertJsonPath('features.till_customers', true);
});
