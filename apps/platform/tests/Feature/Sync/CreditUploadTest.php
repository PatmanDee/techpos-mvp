<?php

use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Credit\CreditTerms;
use App\Domain\Credit\Models\AccountBalance;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Features\TillCredit;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 6 slice 3a, ADR 0033 (CRD-01 to CRD-03, PAY-07, ADR 0002, ADR 0004,
| ADR 0006): the credit book from what tills upload. The server writes every
| account entry: a sale on account charges the customer's account in its
| one currency, with its due date from the terms; a refund paid back to the
| account and a void take it off. Nothing is refused: no customer, credit
| not turned on, over the limit without a manager, or a cashier who may not
| sell on account is kept and flagged.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    $this->customerId = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(new CustomerData('Rudo', '+263772123456'), true, null)->id);
    app(TenantContext::class)->forget();
    creditTerms($this->customerId, 2000);

    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->variantId = (string) Str::uuid7();
});

/**
 * Turns credit on for a customer: a limit in USD and 30 days to pay.
 */
function creditTerms(string $customerId, ?int $limitMinor, string $currency = 'USD', int $days = 30): void
{
    inBusiness(test()->business, fn () => app(UpdateCreditSettings::class)->handle(
        Customer::query()->findOrFail($customerId),
        $limitMinor === null ? null : new CreditTerms(Money::ofMinor($limitMinor, $currency), $days),
        null,
    ));
    app(TenantContext::class)->forget();
}

/**
 * USD 9.50 of bread put on the customer's account (PAY-07).
 *
 * @return list<array<string, mixed>>
 */
function accountSale(?string $customerId, array $sale = [], array $tender = []): array
{
    $items = saleItems(
        sale: ['customer_id' => $customerId, ...$sale],
        line: ['id' => isset($sale['id']) ? (string) Str::uuid7() : test()->saleLineId, 'item_id' => test()->variantId],
        tender: ['kind' => 'account', 'method' => 'account', 'currency' => 'USD', 'amount_minor' => 950, 'rate' => '1', 'in_sale_currency_minor' => 950, ...$tender],
        saleId: $sale['id'] ?? test()->saleId,
    );

    return array_values(array_filter($items, fn (array $item): bool => $item['table'] !== 'sale_change_parts'));
}

/**
 * @return array<string, int>
 */
function accountOf(string $customerId): array
{
    return inBusiness(test()->business, fn () => AccountBalance::query()->where('customer_id', $customerId)->orderBy('currency')->get()
        ->mapWithKeys(fn (AccountBalance $b): array => [$b->currency => $b->balance_minor])->all());
}

/**
 * @return list<array<string, mixed>>
 */
function accountEntries(string $customerId): array
{
    return inBusiness(test()->business, fn () => AccountEntry::query()->where('customer_id', $customerId)->orderBy('occurred_at')->orderBy('id')->get()
        ->map(fn (AccountEntry $e): array => [
            'kind' => $e->kind->value,
            'amount' => (string) Money::ofMinor($e->amount_minor, $e->currency),
            'original' => (string) Money::ofMinor($e->original_minor, $e->original_currency),
            'source' => $e->source_type,
        ])->all());
}

/**
 * @return list<string>
 */
function accountSaleFlags(string $saleId): array
{
    return inBusiness(test()->business, fn () => DB::table('sale_flags')->where('sale_id', $saleId)->orderBy('reason')->pluck('reason')->all());
}

describe('a sale on account (PAY-07, CRD-01)', function () {
    it('charges the customer\'s account, due after their terms', function () {
        upload(accountSale($this->customerId))->assertOk()->assertJsonPath('flagged', []);

        expect(accountOf($this->customerId))->toBe(['USD' => 950])
            ->and(accountEntries($this->customerId))->toBe([['kind' => 'sale_charge', 'amount' => 'USD 9.50', 'original' => 'USD 9.50', 'source' => 'sale']])
            ->and(inBusiness($this->business, fn () => AccountEntry::query()->sole()->due_at?->toIso8601String()))
            ->toBe('2026-12-27T08:15:00+00:00');
    });

    it('writes nothing twice when the same sale is uploaded again', function () {
        $items = accountSale($this->customerId);
        upload($items)->assertOk();
        upload($items)->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => 950])
            ->and(accountEntries($this->customerId))->toHaveCount(1);
    });

    it('keeps a sale on account with no customer, flags it and charges nobody', function () {
        upload(accountSale(null))->assertOk();

        expect(accountSaleFlags($this->saleId))->toBe(['account_without_customer'])
            ->and(inBusiness($this->business, fn () => AccountEntry::query()->count()))->toBe(0);
    });

    it('charges a customer whose credit was turned off, and flags it', function () {
        creditTerms($this->customerId, null);

        upload(accountSale($this->customerId))->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => 950])
            ->and(accountSaleFlags($this->saleId))->toBe(['account_not_enabled']);
    });

    it('flags a charge that takes the balance over the limit (two tills offline)', function () {
        creditTerms($this->customerId, 1500);

        upload(accountSale($this->customerId))->assertOk()->assertJsonPath('flagged', []);
        $second = (string) Str::uuid7();
        upload(accountSale($this->customerId, ['id' => $second, 'receipt_number' => 'HRE1-POS2-000001']), $this->otherToken)->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => 1900])
            ->and(accountSaleFlags($this->saleId))->toBe([])
            ->and(accountSaleFlags($second))->toBe(['account_over_limit']);
    });

    it('accepts a charge over the limit that a manager approved, and audits it', function () {
        creditTerms($this->customerId, 500);

        upload(accountSale($this->customerId, ['credit_approved_by_membership_id' => $this->ownerMembership->id]))->assertOk();

        expect(accountSaleFlags($this->saleId))->toBe([])
            ->and(inBusiness($this->business, fn () => DB::table('audit_log')->where('action', 'sale.credit_limit_approved')->count()))->toBe(1);
    });

    it('flags an approval by someone who may not let a sale go over the limit', function () {
        creditTerms($this->customerId, 500);
        $clerk = stockPerson($this->business, [Permission::Sell], 'Clerk');
        $clerkMembership = inBusiness($this->business, fn () => Membership::query()->where('user_id', $clerk->id)->sole());

        upload(accountSale($this->customerId, ['credit_approved_by_membership_id' => $clerkMembership->id]))->assertOk();

        expect(accountSaleFlags($this->saleId))->toBe(['account_over_limit']);
    });

    it('flags a sale on account by a cashier who may not sell on account', function () {
        $clerk = stockPerson($this->business, [Permission::Sell], 'Clerk');
        $clerkMembership = inBusiness($this->business, fn () => Membership::query()->where('user_id', $clerk->id)->sole());

        upload(accountSale($this->customerId, ['cashier_membership_id' => $clerkMembership->id]))->assertOk();

        expect(accountSaleFlags($this->saleId))->toBe(['account_not_allowed'])
            ->and(accountOf($this->customerId))->toBe(['USD' => 950]);
    });

    it('converts a tender in another currency at the sale\'s stored rate, and flags it', function () {
        upload(accountSale($this->customerId, tender: ['currency' => 'ZWG', 'amount_minor' => 38000, 'rate' => '40']))->assertOk();

        expect(accountEntries($this->customerId))->toBe([['kind' => 'sale_charge', 'amount' => 'USD 9.50', 'original' => 'ZWG 380.00', 'source' => 'sale']])
            ->and(accountSaleFlags($this->saleId))->toBe(['account_currency_mismatch']);
    });

    it('charges the customer a till customer was merged into (ADR 0031)', function () {
        $tillCustomerId = (string) Str::uuid7();
        $added = [
            'op' => 'PUT', 'table' => 'customers', 'id' => $tillCustomerId,
            'data' => ['name' => 'Rudo C', 'phone' => '+263772123456', 'tin' => null, 'vat_number' => null, 'created_by_membership_id' => $this->ownerMembership->id],
            'idempotency_key' => "customers:{$tillCustomerId}", 'device_ts' => '2026-11-27T10:00:00+02:00',
        ];

        upload([$added, ...accountSale($tillCustomerId)])->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => 950])
            ->and(accountOf($tillCustomerId))->toBe([]);
    });
});

describe('refunds and voids (CRD-03)', function () {
    it('takes a refund paid back to the account off what is owed', function () {
        upload(accountSale($this->customerId))->assertOk();
        $items = refundItems(
            refund: ['total_minor' => 950, 'tax_minor' => 127, 'rounding_minor' => 0],
            lines: [['quantity' => '1', 'total_minor' => 950, 'tax_minor' => 127]],
            payouts: [['kind' => 'account', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]],
        );

        upload($items)->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => 0])
            ->and(array_column(accountEntries($this->customerId), 'kind'))->toBe(['sale_charge', 'refund_credit'])
            ->and(reversalFlags($items[0]['id']))->toBe([]);
    });

    it('flags a sale on account refunded in cash', function () {
        upload(accountSale($this->customerId))->assertOk();
        $items = refundItems(
            refund: ['total_minor' => 950, 'tax_minor' => 127, 'rounding_minor' => 0],
            lines: [['quantity' => '1', 'total_minor' => 950, 'tax_minor' => 127]],
            payouts: [['kind' => 'cash', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]],
        );

        upload($items)->assertOk();

        expect(reversalFlags($items[0]['id']))->toBe(['account_not_returned'])
            ->and(accountOf($this->customerId))->toBe(['USD' => 950]);
    });

    it('takes a voided sale on account off what is owed', function () {
        upload(accountSale($this->customerId))->assertOk();

        upload(voidItems())->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => 0])
            ->and(array_column(accountEntries($this->customerId), 'kind'))->toBe(['sale_charge', 'void_reversal']);
    });
});

describe('the ledger', function () {
    it('never changes or deletes an account entry or payment', function (string $sql) {
        upload(accountSale($this->customerId))->assertOk();
        inBusiness($this->business);
        DB::insert(
            "insert into account_payments (id, business_id, customer_id, method, currency, amount_minor, rate, account_currency, account_minor, account_rate, occurred_at)
             values (gen_random_uuid(), ?, ?, 'cash', 'USD', 100, 1, 'USD', 100, 1, now())",
            [$this->business->id, $this->customerId],
        );

        DB::transaction(fn () => DB::statement($sql));
    })->with([
        'update' => ['update account_entries set amount_minor = 1'],
        'delete' => ['delete from account_entries'],
        'payment' => ['update account_payments set amount_minor = 1'],
    ])->throws(QueryException::class);

    it('refuses a raw account entry in another business', function () {
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());
        inBusiness($this->business);

        DB::transaction(fn () => DB::insert(
            "insert into account_entries (id, business_id, customer_id, currency, amount_minor, original_currency, original_minor, kind, source_type, source_id, source_line_id, occurred_at)
             values (gen_random_uuid(), ?, ?, 'USD', 100, 'USD', 100, 'adjustment', 'adjustment', gen_random_uuid(), gen_random_uuid(), now())",
            [$other->id, $this->customerId],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('refuses a raw account payment in another business', function () {
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());
        inBusiness($this->business);

        DB::transaction(fn () => DB::insert(
            "insert into account_payments (id, business_id, customer_id, method, currency, amount_minor, rate, account_currency, account_minor, account_rate, occurred_at)
             values (gen_random_uuid(), ?, ?, 'cash', 'USD', 100, 1, 'USD', 100, 1, now())",
            [$other->id, $this->customerId],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('does not show one business\'s account to another', function () {
        upload(accountSale($this->customerId))->assertOk();
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());

        expect(inBusiness($other, fn () => [AccountEntry::query()->count(), AccountBalance::query()->count()]))->toBe([0, 0]);
    });

    it('rebuilds the balances from the entries', function () {
        upload(accountSale($this->customerId))->assertOk();
        inBusiness($this->business, fn () => DB::table('account_balances')->update(['balance_minor' => 999]));
        app(TenantContext::class)->forget();

        Artisan::call('credit:rebuild-balances');

        expect(accountOf($this->customerId))->toBe(['USD' => 950]);
    });
});

describe('the till flag (ADR 0025 slice 16)', function () {
    it('tells the till whether selling on account is on', function () {
        $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

        $show()->assertJsonPath('features.till_credit', false);

        app('auth')->forgetGuards();
        Feature::for($this->business)->activate(TillCredit::class);

        $show()->assertJsonPath('features.till_credit', true);
    });
});

/**
 * CRD-03, ADR 0034 (slice 4c): a payment taken on a till, USD 5.00 in cash
 * against a USD account, in the till's shift.
 *
 * @return list<array<string, mixed>>
 */
function tillPayment(?string $customerId, array $payment = []): array
{
    $id = $payment['id'] ?? (string) Str::uuid7();

    return [[
        'op' => 'PUT',
        'table' => 'account_payments',
        'id' => $id,
        'data' => [
            'id' => $id,
            'customer_id' => $customerId,
            'payment_method_id' => null,
            'method' => 'cash',
            'currency' => 'USD',
            'amount_minor' => 500,
            'rate' => '1',
            'account_currency' => 'USD',
            'account_minor' => 500,
            'account_rate' => '1',
            'reference' => null,
            'membership_id' => test()->ownerMembership->id,
            'shift_id' => null,
            ...$payment,
        ],
        'idempotency_key' => "account_payments:{$id}",
        'device_ts' => '2026-11-27T15:00:00+02:00',
    ]];
}

/**
 * @return list<string>
 */
function tillPaymentFlags(): array
{
    return inBusiness(test()->business, fn () => DB::table('shift_flags')->where('source_type', 'account_payment')->orderBy('reason')->pluck('reason')->all());
}

describe('payments taken on the till (CRD-03, ADR 0034 slice 4c)', function () {
    it('takes a payment off the account, puts the cash in the shift\'s drawer and audits it', function () {
        $shiftId = (string) Str::uuid7();

        upload(tillPayment($this->customerId, ['shift_id' => $shiftId]))->assertOk();

        $movement = inBusiness($this->business, fn () => DB::table('cash_movements')->where('source_type', 'account_payment')->sole());
        $payment = inBusiness($this->business, fn () => DB::table('account_payments')->sole());

        expect(accountOf($this->customerId))->toBe(['USD' => -500])
            ->and(accountEntries($this->customerId))->toBe([['kind' => 'payment', 'amount' => 'USD -5.00', 'original' => 'USD -5.00', 'source' => 'payment']])
            ->and($movement->reason)->toBe('account_payment')
            ->and($movement->amount_minor)->toBe(500)
            ->and($movement->shift_id)->toBe($shiftId)
            ->and($payment->store_id)->toBe($this->device->store_id)
            ->and($payment->device_id)->toBe($this->device->id)
            ->and(audited($this->business, 'credit.payment_recorded')->after)->toEqual(['currency' => 'USD', 'amount_minor' => 500]);
    });

    it('flags, and still posts, a payment taken by someone who may not handle accounts', function () {
        $clerk = stockPerson($this->business, [Permission::Sell], 'Clerk');
        $clerkMembership = inBusiness($this->business, fn () => Membership::query()->where('user_id', $clerk->id)->sole());

        upload(tillPayment($this->customerId, ['membership_id' => $clerkMembership->id]))->assertOk();

        expect(tillPaymentFlags())->toBe(['account_payment_not_allowed'])
            ->and(accountOf($this->customerId))->toBe(['USD' => -500]);
    });

    it('writes nothing twice when the same payment is uploaded again', function () {
        $items = tillPayment($this->customerId);
        upload($items)->assertOk();
        upload($items)->assertOk();

        expect(accountEntries($this->customerId))->toHaveCount(1);
    });

    it('moves no cash for a payment by EcoCash', function () {
        upload(tillPayment($this->customerId, ['method' => 'ecocash', 'reference' => 'MP99']))->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => -500])
            ->and(inBusiness($this->business, fn () => DB::table('cash_movements')->count()))->toBe(0);
    });

    it('keeps the till\'s rate and converted amount, never working them out again (ADR 0002)', function () {
        upload(tillPayment($this->customerId, ['currency' => 'ZWG', 'amount_minor' => 20000, 'rate' => '40', 'account_minor' => 500]))->assertOk();

        expect(accountEntries($this->customerId))->toBe([['kind' => 'payment', 'amount' => 'USD -5.00', 'original' => 'ZWG -200.00', 'source' => 'payment']]);
    });

    it('keeps a payment for a customer the server does not know, flagged, and takes it off no account', function () {
        upload(tillPayment((string) Str::uuid7()))->assertOk()->assertJsonPath('flagged.0.reason', 'account_customer_missing');

        expect(tillPaymentFlags())->toBe(['account_customer_missing'])
            ->and(inBusiness($this->business, fn () => AccountEntry::query()->count()))->toBe(0)
            ->and(inBusiness($this->business, fn () => DB::table('cash_movements')->count()))->toBe(1);
    });

    it('takes a payment from an erased customer, flagged', function () {
        inBusiness($this->business, fn () => app(ManageCustomers::class)->erase(Customer::query()->findOrFail($this->customerId), null));
        app(TenantContext::class)->forget();

        upload(tillPayment($this->customerId))->assertOk();

        expect(tillPaymentFlags())->toBe(['account_customer_erased'])
            ->and(accountOf($this->customerId))->toBe(['USD' => -500]);
    });

    it('flags a payment in another account currency and posts nothing', function () {
        upload(tillPayment($this->customerId, ['account_currency' => 'ZWG', 'account_minor' => 20000, 'account_rate' => '40']))->assertOk();

        expect(tillPaymentFlags())->toBe(['account_currency_mismatch'])
            ->and(accountEntries($this->customerId))->toBe([]);
    });

    it('takes it off the account of the customer a till customer was merged into', function () {
        $tillCustomerId = (string) Str::uuid7();
        $added = [
            'op' => 'PUT', 'table' => 'customers', 'id' => $tillCustomerId,
            'data' => ['name' => 'Rudo C', 'phone' => '+263772123456', 'tin' => null, 'vat_number' => null, 'created_by_membership_id' => $this->ownerMembership->id],
            'idempotency_key' => "customers:{$tillCustomerId}", 'device_ts' => '2026-11-27T10:00:00+02:00',
        ];

        upload([$added, ...tillPayment($tillCustomerId)])->assertOk();

        expect(accountOf($this->customerId))->toBe(['USD' => -500]);
    });

    it('refuses a payment of nothing', function () {
        upload(tillPayment($this->customerId, ['amount_minor' => 0]))->assertOk()->assertJsonPath('flagged.0.reason', 'invalid');
    });
});
