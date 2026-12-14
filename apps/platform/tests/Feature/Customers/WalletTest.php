<?php

use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\Models\WalletEntry;
use App\Domain\Wallet\WalletEntryKind;
use App\Domain\Wallet\WalletLedger;
use App\Domain\Wallet\WalletPost;
use App\Models\User;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Stage 6 slice 2a, ADR 0032 (WAL-01, WAL-05, CUS-05): store credit in the
| back office. A customer's page shows their balance per currency and the
| latest entries; a manager can adjust it with a note; erasing is refused
| while any balance is not zero; the liability report lists every balance
| per currency as at any day.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->rudo = walletBackOfficeCustomer('Rudo Chikwanha', '+263772123456');
    $this->actingAs($this->owner);
});

function walletBackOfficeCustomer(string $name, string $phone): Customer
{
    $customer = inBusiness(test()->business, fn () => app(ManageCustomers::class)->create(new CustomerData($name, $phone), true, null));
    app(TenantContext::class)->forget();

    return $customer;
}

/**
 * A wallet entry as a till's sale would write it, at a given Harare time.
 */
function walletCredit(Customer $customer, int $minor, string $currency = 'USD', string $at = '2026-12-10T10:00:00+02:00'): void
{
    inBusiness(test()->business, fn () => app(WalletLedger::class)->post(new WalletPost(
        customerId: $customer->id,
        amount: Money::ofMinor($minor, $currency),
        kind: $minor > 0 ? WalletEntryKind::ChangeCredit : WalletEntryKind::TenderDebit,
        sourceType: 'sale',
        sourceId: (string) Str::uuid7(),
        sourceLineId: (string) Str::uuid7(),
        occurredAt: CarbonImmutable::parse($at),
    )));
    app(TenantContext::class)->forget();
}

function adjustWallet(Customer $customer, array $form = []): TestResponse
{
    return test()->post(route('business.customers.wallet.adjust', $customer), [
        'currency' => 'USD',
        'amount' => '5.00',
        'direction' => 'credit',
        'note' => 'Goodwill for a late delivery',
        'key' => (string) Str::uuid7(),
        ...$form,
    ]);
}

/**
 * @return array<string, int>
 */
function walletBalancesOf(Customer $customer): array
{
    $balances = inBusiness(test()->business, fn () => app(WalletLedger::class)->balances([$customer->id]));

    return collect($balances)->mapWithKeys(fn (Money $m): array => [$m->getCurrency()->getCurrencyCode() => $m->getMinorAmount()->toInt()])->all();
}

describe('a customer\'s store credit (WAL-01)', function () {
    it('shows the balance in each currency and the latest entries', function () {
        walletCredit($this->rudo, 50);
        walletCredit($this->rudo, 1200, 'ZWG', '2026-12-11T09:00:00+02:00');

        $this->get(route('business.customers.show', $this->rudo))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('wallet.balances', [
                ['currency' => 'USD', 'minor' => 50, 'amount' => '0.50'],
                ['currency' => 'ZWG', 'minor' => 1200, 'amount' => '12.00'],
            ])
            ->has('wallet.entries', 2)
            ->where('wallet.entries.0.kind', 'change_credit')
            ->where('wallet.entries.0.amount.amount', '12.00')
            ->where('wallet.can_adjust', true));
    });

    it('sums the customer and everyone merged into them (balancesOf)', function () {
        $merged = walletBackOfficeCustomer('Rudo C', '+263772999888');
        inBusiness($this->business, fn () => DB::table('customers')->where('id', $merged->id)->update(['merged_into_id' => $this->rudo->id, 'phone' => null]));
        app(TenantContext::class)->forget();
        walletCredit($this->rudo, 200);
        walletCredit($merged, 300);
        walletCredit($merged, 700, 'ZWG');

        $balances = inBusiness($this->business, fn () => app(WalletLedger::class)->balancesOf(Customer::query()->findOrFail($this->rudo->id)));

        expect(array_map(fn (Money $m): string => (string) $m, $balances))->toBe(['USD 5.00', 'ZWG 7.00']);
    });

    it('shows no store credit for a customer who never had any', function () {
        $this->get(route('business.customers.show', $this->rudo))->assertInertia(fn (Assert $page) => $page
            ->where('wallet.balances', [])->where('wallet.entries', []));
    });
});

describe('adjusting store credit', function () {
    it('credits and debits with a note, as a reversing entry', function () {
        adjustWallet($this->rudo)->assertRedirect()->assertSessionHasNoErrors();
        adjustWallet($this->rudo, ['amount' => '1.25', 'direction' => 'debit', 'note' => 'Typed the wrong amount'])->assertSessionHasNoErrors();

        expect(walletBalancesOf($this->rudo))->toBe(['USD' => 375])
            ->and(inBusiness($this->business, fn () => WalletEntry::query()->orderBy('amount_minor')->pluck('note', 'amount_minor')->all()))
            ->toBe([-125 => 'Typed the wrong amount', 500 => 'Goodwill for a late delivery']);
    });

    it('writes once when the same form is sent twice', function () {
        $key = (string) Str::uuid7();
        adjustWallet($this->rudo, ['key' => $key]);
        adjustWallet($this->rudo, ['key' => $key]);

        expect(walletBalancesOf($this->rudo))->toBe(['USD' => 500]);
    });

    it('refuses a bad adjustment', function (array $form, string $field) {
        adjustWallet($this->rudo, $form)->assertSessionHasErrors($field);

        expect(walletBalancesOf($this->rudo))->toBe([]);
    })->with([
        'no amount' => [['amount' => ''], 'amount'],
        'zero' => [['amount' => '0.00'], 'amount'],
        'too many decimals' => [['amount' => '1.005'], 'amount'],
        'below zero' => [['amount' => '-5'], 'amount'],
        'a currency the business does not use' => [['currency' => 'EUR'], 'currency'],
        'no note' => [['note' => ''], 'note'],
        'no direction' => [['direction' => 'sideways'], 'direction'],
    ]);

    it('lets a manager adjust and keeps out someone who only manages customers', function () {
        $manager = User::factory()->withTwoFactor()->create();
        addMember($this->business, $manager, SystemRole::Manager);
        $this->actingAs($manager);
        adjustWallet($this->rudo)->assertSessionHasNoErrors();

        $clerk = stockPerson($this->business, [Permission::ManageCustomers]);
        $this->actingAs($clerk);
        adjustWallet($this->rudo)->assertForbidden();
        $this->get(route('business.customers.show', $this->rudo))->assertInertia(fn (Assert $page) => $page->where('wallet.can_adjust', false));

        expect(walletBalancesOf($this->rudo))->toBe(['USD' => 500]);
    });

    it('says what happened in Activity, with no note or personal details in the log', function () {
        adjustWallet($this->rudo);

        $summaries = array_column($this->get(route('business.activity', ['area' => 'customers']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries[0])->toBe('Adjusted Rudo Chikwanha\'s store credit by USD 5.00')
            ->and(inBusiness($this->business, fn () => DB::table('audit_log')->where('action', 'wallet.adjusted')->get()->toJson()))
            ->not->toContain('Goodwill')->not->toContain('Rudo')->not->toContain('772123456');
    });

    it('does not adjust another business\'s customer', function () {
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other);
        adjustWallet($this->rudo)->assertNotFound();
    });
});

describe('erasing a customer with store credit (CUS-05)', function () {
    it('refuses while a balance is not zero, in any currency', function () {
        walletCredit($this->rudo, 1200, 'ZWG');

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertSessionHasErrors(['confirm' => 'Rudo Chikwanha still has store credit of ZWG 12.00. Bring it to zero first.']);

        expect(inBusiness($this->business, fn () => Customer::query()->find($this->rudo->id))->erased_at)->toBeNull();
    });

    it('refuses while an overdrawn balance is owed', function () {
        walletCredit($this->rudo, -300);

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertSessionHasErrors('confirm');
    });

    it('erases once the balance is brought to zero', function () {
        walletCredit($this->rudo, 500);
        adjustWallet($this->rudo, ['direction' => 'debit', 'note' => 'Paid out in cash']);

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertRedirect(route('business.customers.index'));
    });

    it('counts the balance of a customer merged into them', function () {
        $merged = walletBackOfficeCustomer('Rudo C', '+263772999888');
        inBusiness($this->business, fn () => DB::table('customers')->where('id', $merged->id)->update(['merged_into_id' => $this->rudo->id, 'phone' => null]));
        app(TenantContext::class)->forget();
        walletCredit($merged, 100);

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertSessionHasErrors('confirm');
    });
});

describe('the liability report (WAL-05)', function () {
    beforeEach(function () {
        $this->farai = walletBackOfficeCustomer('Farai Ncube', '+263712000111');
        $this->chipo = walletBackOfficeCustomer('Chipo Dube', '+263733000222');
        walletCredit($this->rudo, 500, 'USD', '2026-12-01T09:00:00+02:00');
        walletCredit($this->rudo, 1200, 'ZWG', '2026-12-05T09:00:00+02:00');
        walletCredit($this->farai, 250, 'USD', '2026-12-03T09:00:00+02:00');
        walletCredit($this->chipo, 400, 'USD', '2026-12-02T09:00:00+02:00');
        walletCredit($this->chipo, -600, 'USD', '2026-12-04T09:00:00+02:00');
        walletCredit($this->farai, -250, 'USD', '2026-12-06T23:30:00+02:00');
    });

    it('lists what is owed and overdrawn per currency, as at the end of a Harare day', function () {
        $this->get(route('business.store-credit.index', ['as_at' => '2026-12-06']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('business/store-credit/index')
            ->where('as_at', '2026-12-06')
            ->where('totals', [
                ['currency' => 'USD', 'owed' => ['currency' => 'USD', 'minor' => 500, 'amount' => '5.00'], 'overdrawn' => ['currency' => 'USD', 'minor' => -200, 'amount' => '-2.00'], 'customers' => 2],
                ['currency' => 'ZWG', 'owed' => ['currency' => 'ZWG', 'minor' => 1200, 'amount' => '12.00'], 'overdrawn' => ['currency' => 'ZWG', 'minor' => 0, 'amount' => '0.00'], 'customers' => 1],
            ])
            ->has('customers.data', 2)
            ->where('customers.data.0.name', 'Chipo Dube')
            ->where('customers.data.0.balances.0.amount', '-2.00')
            ->where('customers.data.1.name', 'Rudo Chikwanha'));
    });

    it('leaves out what happened after the day asked for', function () {
        $this->get(route('business.store-credit.index', ['as_at' => '2026-12-03']))->assertInertia(fn (Assert $page) => $page
            ->where('totals.0.owed.minor', 1150)
            ->where('totals.0.customers', 3)
            ->has('totals', 1));
    });

    it('downloads the list as CSV', function () {
        $response = $this->get(route('business.store-credit.export', ['as_at' => '2026-12-06']))->assertOk();

        expect($response->headers->get('content-type'))->toContain('text/csv')
            ->and($response->streamedContent())->toBe(implode("\n", [
                'Customer,"Mobile number",Currency,Balance',
                '"Chipo Dube",+263733000222,USD,-2.00',
                '"Rudo Chikwanha",+263772123456,USD,5.00',
                '"Rudo Chikwanha",+263772123456,ZWG,12.00',
            ])."\n");
    });

    it('is open to anyone who reads reports or manages customers, and no one else', function () {
        $reader = stockPerson($this->business, [Permission::ViewReports], 'Reader');
        $keeper = stockPerson($this->business, [Permission::ManageCustomers], 'Keeper');
        $clerk = stockPerson($this->business, [Permission::ReceiveStock], 'Clerk');

        $this->actingAs($reader)->get(route('business.store-credit.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_open', false));
        $this->actingAs($keeper)->get(route('business.store-credit.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_open', true));
        $this->actingAs($clerk)->get(route('business.store-credit.index'))->assertForbidden();
        $this->actingAs($clerk)->get(route('business.store-credit.export'))->assertForbidden();
    });

    it('refuses a day that is not a date', function () {
        $this->get(route('business.store-credit.index', ['as_at' => 'yesterday']))->assertSessionHasErrors('as_at');
    });
});
