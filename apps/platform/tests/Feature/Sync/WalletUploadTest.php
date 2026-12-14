<?php

use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\Actions\AdjustWallet;
use App\Domain\Wallet\Models\WalletBalance;
use App\Domain\Wallet\Models\WalletEntry;
use App\Features\TillWallet;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 6 slice 2a, ADR 0032 (WAL-01 to WAL-03, ADR 0002, ADR 0004,
| ADR 0006): the store credit wallet. The server writes every wallet entry
| from what tills upload (change to the wallet, wallet tenders, refunds to
| the wallet and voids); no till writes one. One balance per customer and
| currency. Nothing is refused: an overdraw or a wallet with no customer is
| kept and flagged.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    $this->customerId = walletCustomer('Rudo', '+263772123456');
    app(TenantContext::class)->forget();

    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->variantId = (string) Str::uuid7();
});

function walletCustomer(string $name, string $phone): string
{
    return inBusiness(test()->business, fn () => app(ManageCustomers::class)->create(new CustomerData($name, $phone), true, null)->id);
}

/**
 * USD 9.50 of bread, paid USD 10 cash with the USD 0.50 change credited to
 * the wallet (WAL-02).
 *
 * @return list<array<string, mixed>>
 */
function changeToWalletSale(?string $customerId, array $sale = []): array
{
    return saleItems(
        sale: ['customer_id' => $customerId, ...$sale],
        line: walletSaleLine($sale),
        change: ['kind' => 'wallet', 'currency' => 'USD', 'amount_minor' => 50, 'rate' => '1', 'in_sale_currency_minor' => 50],
        saleId: $sale['id'] ?? test()->saleId,
    );
}

/**
 * USD 9.50 paid from the wallet, in USD or in ZWG at 40, with no change.
 *
 * @return list<array<string, mixed>>
 */
function walletPaidSale(?string $customerId, array $sale = [], array $tender = []): array
{
    $items = saleItems(
        sale: ['customer_id' => $customerId, ...$sale],
        line: walletSaleLine($sale),
        tender: ['kind' => 'wallet', 'method' => 'store_credit', 'currency' => 'USD', 'amount_minor' => 950, 'rate' => '1', 'in_sale_currency_minor' => 950, ...$tender],
        saleId: $sale['id'] ?? test()->saleId,
    );

    return array_values(array_filter($items, fn (array $item): bool => $item['table'] !== 'sale_change_parts'));
}

/**
 * The bread line: the one refunds name for the test's own sale, a new one
 * for any other sale.
 *
 * @return array<string, string>
 */
function walletSaleLine(array $sale): array
{
    return ['id' => isset($sale['id']) ? (string) Str::uuid7() : test()->saleLineId, 'item_id' => test()->variantId];
}

/**
 * A refund of the whole sale (USD 9.50, VAT 1.27), paid back as given.
 *
 * @param  list<array<string, mixed>>  $payouts
 * @return list<array<string, mixed>>
 */
function walletRefund(array $payouts, array $refund = [], string $at = '2026-11-27T11:00:00+02:00'): array
{
    return refundItems(
        refund: ['total_minor' => 950, 'tax_minor' => 127, 'rounding_minor' => 0, ...$refund],
        lines: [['quantity' => '1', 'total_minor' => 950, 'tax_minor' => 127]],
        payouts: $payouts,
        at: $at,
    );
}

/**
 * Credit put on the wallet in the back office (an adjustment), in USD.
 */
function walletOpening(string $customerId, int $minor): void
{
    inBusiness(test()->business, fn () => app(AdjustWallet::class)->handle(
        Customer::query()->findOrFail($customerId), Money::ofMinor($minor, 'USD'), 'Opening balance', null, (string) Str::uuid7(),
    ));
    app(TenantContext::class)->forget();
}

/**
 * @return array<string, int> Currency => balance, for the customer.
 */
function walletOf(string $customerId): array
{
    return inBusiness(test()->business, fn () => WalletBalance::query()->where('customer_id', $customerId)->orderBy('currency')->get()
        ->mapWithKeys(fn (WalletBalance $b): array => [$b->currency => $b->balance_minor])->all());
}

/**
 * @return list<array{kind: string, currency: string, amount: int, source: string}>
 */
function walletEntries(string $customerId): array
{
    return inBusiness(test()->business, fn () => WalletEntry::query()->where('customer_id', $customerId)->orderBy('occurred_at')->orderBy('id')->get()
        ->map(fn (WalletEntry $e): array => ['kind' => $e->kind->value, 'currency' => $e->currency, 'amount' => $e->amount_minor, 'source' => $e->source_type])->all());
}

/**
 * @return list<string>
 */
function walletSaleFlags(string $saleId): array
{
    return inBusiness(test()->business, fn () => DB::table('sale_flags')->where('sale_id', $saleId)->orderBy('reason')->pluck('reason')->all());
}

describe('change to the wallet (WAL-02)', function () {
    it('credits the customer in the change currency, exactly', function () {
        upload(changeToWalletSale($this->customerId))->assertOk()->assertJsonPath('flagged', []);

        expect(walletOf($this->customerId))->toBe(['USD' => 50])
            ->and(walletEntries($this->customerId))->toBe([['kind' => 'change_credit', 'currency' => 'USD', 'amount' => 50, 'source' => 'sale']]);
    });

    it('writes nothing twice when the same sale is uploaded again', function () {
        $items = changeToWalletSale($this->customerId);
        upload($items)->assertOk();
        upload($items)->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 50])
            ->and(walletEntries($this->customerId))->toHaveCount(1);
    });

    it('keeps a sale with wallet change and no customer, flags it and credits nobody', function () {
        upload(changeToWalletSale(null))->assertOk();

        expect(walletSaleFlags($this->saleId))->toBe(['wallet_without_customer'])
            ->and(inBusiness($this->business, fn () => WalletEntry::query()->count()))->toBe(0);
    });

    it('credits the customer a till customer was merged into (same number, ADR 0031)', function () {
        $tillCustomerId = (string) Str::uuid7();
        $added = [
            'op' => 'PUT', 'table' => 'customers', 'id' => $tillCustomerId,
            'data' => ['name' => 'Rudo C', 'phone' => '+263772123456', 'tin' => null, 'vat_number' => null, 'created_by_membership_id' => $this->ownerMembership->id],
            'idempotency_key' => "customers:{$tillCustomerId}", 'device_ts' => '2026-11-27T10:00:00+02:00',
        ];

        upload([$added, ...changeToWalletSale($tillCustomerId)])->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 50])
            ->and(walletOf($tillCustomerId))->toBe([]);
    });

    it('keeps a credit for a customer erased before the sale synced, and flags it', function () {
        inBusiness($this->business, fn () => app(ManageCustomers::class)->erase(Customer::query()->findOrFail($this->customerId), null));

        upload(changeToWalletSale($this->customerId))->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 50])
            ->and(walletSaleFlags($this->saleId))->toBe(['wallet_customer_erased']);
    });
});

describe('paying from the wallet', function () {
    it('takes the tender from the balance in its own currency', function () {
        upload(changeToWalletSale($this->customerId, ['id' => (string) Str::uuid7(), 'receipt_number' => 'HRE1-POS1-000009']))->assertOk();
        upload(walletPaidSale($this->customerId, tender: ['currency' => 'ZWG', 'amount_minor' => 38000, 'rate' => '40', 'in_sale_currency_minor' => 950]))->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 50, 'ZWG' => -38000])
            ->and(walletEntries($this->customerId)[1])->toBe(['kind' => 'tender_debit', 'currency' => 'ZWG', 'amount' => -38000, 'source' => 'sale']);
    });

    it('keeps a sale two tills paid from the same credit offline, and flags the overdraw', function () {
        walletOpening($this->customerId, 1000);

        upload(walletPaidSale($this->customerId))->assertOk()->assertJsonPath('flagged', []);
        $second = (string) Str::uuid7();
        upload(walletPaidSale($this->customerId, ['id' => $second, 'receipt_number' => 'HRE1-POS2-000001']), $this->otherToken)
            ->assertOk()->assertJsonCount(3, 'acked');

        expect(walletOf($this->customerId))->toBe(['USD' => -900])
            ->and(walletSaleFlags($this->saleId))->toBe([])
            ->and(walletSaleFlags($second))->toBe(['wallet_overdrawn']);
    });

    it('keeps a wallet tender with no customer, and flags it', function () {
        upload(walletPaidSale(null))->assertOk();

        expect(walletSaleFlags($this->saleId))->toBe(['wallet_without_customer']);
    });
});

describe('refunds to the wallet (WAL-03)', function () {
    it('credits the sale\'s customer, now that refunds to the wallet are on', function () {
        upload(soldItemsFor($this->customerId))->assertOk();
        $items = walletRefund([['kind' => 'wallet', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]]);

        upload($items)->assertOk()->assertJsonPath('flagged', []);

        expect(walletOf($this->customerId))->toBe(['USD' => 950])
            ->and(walletEntries($this->customerId))->toBe([['kind' => 'refund_credit', 'currency' => 'USD', 'amount' => 950, 'source' => 'refund']])
            ->and(reversalFlags($items[0]['id']))->toBe([]);
    });

    it('credits the customer named on the refund when the sale had none', function () {
        upload(soldItemsFor(null))->assertOk();
        $items = walletRefund([['kind' => 'wallet', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]], ['customer_id' => $this->customerId]);

        upload($items)->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 950])
            ->and(reversalFlags($items[0]['id']))->toBe([]);
    });

    it('keeps a refund to the wallet with no customer, and flags it', function () {
        upload(soldItemsFor(null))->assertOk();
        $items = walletRefund([['kind' => 'wallet', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]]);

        upload($items)->assertOk();

        expect(reversalFlags($items[0]['id']))->toBe(['wallet_without_customer'])
            ->and(inBusiness($this->business, fn () => WalletEntry::query()->count()))->toBe(0);
    });

    it('flags a sale paid from the wallet and refunded in cash', function () {
        upload(walletPaidSale($this->customerId))->assertOk();
        $items = walletRefund([['kind' => 'cash', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]]);

        upload($items)->assertOk();

        expect(reversalFlags($items[0]['id']))->toBe(['wallet_not_returned'])
            ->and(walletOf($this->customerId))->toBe(['USD' => -950]);
    });

    it('accepts the part the wallet paid going back to the wallet and the rest in cash', function () {
        walletOpening($this->customerId, 300);
        $items = saleItems(
            sale: ['customer_id' => $this->customerId],
            line: ['id' => $this->saleLineId, 'item_id' => $this->variantId],
            tender: ['kind' => 'wallet', 'method' => 'store_credit', 'currency' => 'USD', 'amount_minor' => 300, 'rate' => '1', 'in_sale_currency_minor' => 300],
            change: ['currency' => 'USD', 'amount_minor' => 50, 'rate' => '1', 'in_sale_currency_minor' => 50],
            saleId: $this->saleId,
        );
        $cashId = (string) Str::uuid7();
        $items[] = [
            'op' => 'PUT', 'table' => 'sale_tenders', 'id' => $cashId,
            'data' => ['id' => $cashId, 'sale_id' => $this->saleId, 'position' => 2, 'kind' => 'cash', 'method' => 'cash', 'currency' => 'USD', 'amount_minor' => 700, 'rate' => '1', 'in_sale_currency_minor' => 700, 'fee_minor' => null],
            'idempotency_key' => "sale_tenders:{$cashId}", 'device_ts' => '2026-11-27T10:15:00+02:00',
        ];
        upload($items)->assertOk()->assertJsonPath('flagged', []);

        $refund = walletRefund([
            ['kind' => 'wallet', 'amount_minor' => 300, 'in_sale_currency_minor' => 300],
            ['kind' => 'cash', 'amount_minor' => 650, 'in_sale_currency_minor' => 650],
        ]);
        upload($refund)->assertOk();

        expect(reversalFlags($refund[0]['id']))->toBe([])
            ->and(walletOf($this->customerId))->toBe(['USD' => 300]);
    });

    it('credits the wallet when the sale arrives after its refund', function () {
        $items = walletRefund([['kind' => 'wallet', 'amount_minor' => 950, 'in_sale_currency_minor' => 950]]);
        upload($items)->assertOk();
        expect(walletOf($this->customerId))->toBe([]);

        upload(soldItemsFor($this->customerId))->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 950])
            ->and(reversalFlags($items[0]['id']))->toBe(['original_arrived', 'original_missing']);
    });
});

describe('voids', function () {
    it('puts a wallet tender back and takes wallet change back', function () {
        upload(changeToWalletSale($this->customerId, ['id' => $first = (string) Str::uuid7(), 'receipt_number' => 'HRE1-POS1-000009']))->assertOk();
        upload(walletPaidSale($this->customerId))->assertOk();

        upload(voidItems())->assertOk();
        upload(voidItems(['sale_id' => $first]))->assertOk();

        expect(walletOf($this->customerId))->toBe(['USD' => 0])
            ->and(array_column(walletEntries($this->customerId), 'kind'))
            ->toBe(['change_credit', 'tender_debit', 'void_reversal', 'void_reversal']);
    });
});

describe('the ledger', function () {
    it('never changes or deletes a wallet entry', function (string $sql) {
        upload(changeToWalletSale($this->customerId))->assertOk();
        inBusiness($this->business);

        DB::transaction(fn () => DB::statement($sql));
    })->with([
        'update' => ['update wallet_entries set amount_minor = 1'],
        'delete' => ['delete from wallet_entries'],
    ])->throws(QueryException::class);

    it('refuses a raw wallet entry in another business', function () {
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());
        inBusiness($this->business);

        DB::transaction(fn () => DB::insert(
            "insert into wallet_entries (id, business_id, customer_id, currency, amount_minor, kind, source_type, source_id, source_line_id, occurred_at)
             values (gen_random_uuid(), ?, ?, 'USD', 100, 'adjustment', 'adjustment', gen_random_uuid(), gen_random_uuid(), now())",
            [$other->id, $this->customerId],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('does not show one business\'s balances to another', function () {
        upload(changeToWalletSale($this->customerId))->assertOk();
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());

        expect(inBusiness($other, fn () => [WalletEntry::query()->count(), WalletBalance::query()->count()]))->toBe([0, 0]);
    });

    it('rebuilds the balances from the entries', function () {
        upload(changeToWalletSale($this->customerId))->assertOk();
        inBusiness($this->business, fn () => DB::table('wallet_balances')->update(['balance_minor' => 999]));
        app(TenantContext::class)->forget();

        Artisan::call('wallet:rebuild-balances');

        expect(walletOf($this->customerId))->toBe(['USD' => 50]);
    });

    it('tells the till whether paying from and crediting to the wallet is on (ADR 0025 slice 15)', function () {
        $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

        $show()->assertJsonPath('features.till_wallet', false);

        app('auth')->forgetGuards();
        Feature::for($this->business)->activate(TillWallet::class);

        $show()->assertJsonPath('features.till_wallet', true);
    });

    it('tells the till refunds to the wallet are on', function () {
        $this->withToken($this->token)->getJson('/api/v1/device')->assertOk()->assertJsonPath('features.refund_to_wallet', true);
    });
});

/**
 * The two loaves of soldItems(), for a customer.
 *
 * @return list<array<string, mixed>>
 */
function soldItemsFor(?string $customerId): array
{
    return saleItems(
        sale: ['customer_id' => $customerId],
        line: ['id' => test()->saleLineId, 'item_id' => test()->variantId],
        saleId: test()->saleId,
    );
}
