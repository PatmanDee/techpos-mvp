<?php

use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Currency\Actions\SetExchangeRate;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Stage 6 slice 3a, ADR 0033 (CRD-01, CRD-03, CRD-07, CUS-05): the credit
| book in the back office. Credit is turned on per customer with one
| account currency, a limit and days to pay; payments are recorded in any
| currency the business uses and converted once at today's rate; mistakes
| are put right with an adjustment; the paper book's balance comes in once
| as an opening balance. Every change is audited without personal details,
| and a customer who owes, or is owed, cannot be erased.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->rudo = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(new CustomerData('Rudo Chikwanha', '+263772123456'), true, null));
    app(TenantContext::class)->forget();
    $this->actingAs($this->owner);
});

function creditSettings(Customer $customer, array $form = []): TestResponse
{
    return test()->put(route('business.customers.credit.settings', $customer), [
        'enabled' => true,
        'currency' => 'USD',
        'limit' => '50.00',
        'terms_days' => '30',
        ...$form,
    ]);
}

function creditPayment(Customer $customer, array $form = []): TestResponse
{
    return test()->post(route('business.customers.credit.payment', $customer), [
        'currency' => 'USD',
        'amount' => '10.00',
        'method' => 'cash',
        'reference' => null,
        'key' => (string) Str::uuid7(),
        ...$form,
    ]);
}

function creditAdjust(Customer $customer, array $form = []): TestResponse
{
    return test()->post(route('business.customers.credit.adjust', $customer), [
        'amount' => '2.00',
        'direction' => 'credit',
        'note' => 'Charged twice for the cement',
        'key' => (string) Str::uuid7(),
        ...$form,
    ]);
}

function creditOpening(Customer $customer, array $form = []): TestResponse
{
    return test()->post(route('business.customers.credit.opening', $customer), [
        'amount' => '35.00',
        'on' => '2026-11-01',
        ...$form,
    ]);
}

/**
 * The customer's balance in their account currency, as minor units.
 *
 * @return array<string, int>
 */
function owedBy(Customer $customer): array
{
    return inBusiness(test()->business, fn () => DB::table('account_balances')->where('customer_id', $customer->id)->orderBy('currency')->pluck('balance_minor', 'currency')
        ->map(fn (mixed $v): int => (int) $v)->all());
}

function freshCustomer(Customer $customer): Customer
{
    $fresh = inBusiness(test()->business, fn () => Customer::query()->findOrFail($customer->id));
    app(TenantContext::class)->forget();

    return $fresh;
}

describe('turning credit on (CRD-01)', function () {
    it('sets the account currency, the limit and the days to pay', function () {
        creditSettings($this->rudo)->assertRedirect(route('business.customers.show', $this->rudo))->assertSessionHasNoErrors();

        $rudo = freshCustomer($this->rudo);
        expect([$rudo->credit_enabled, $rudo->credit_currency, $rudo->credit_limit_minor, $rudo->credit_terms_days])
            ->toBe([true, 'USD', 5000, 30]);
    });

    it('turns credit off and keeps the account', function () {
        creditSettings($this->rudo);
        creditSettings($this->rudo, ['enabled' => false])->assertSessionHasNoErrors();

        $rudo = freshCustomer($this->rudo);
        expect([$rudo->credit_enabled, $rudo->credit_currency])->toBe([false, 'USD']);
    });

    it('refuses bad terms', function (array $form, string $field) {
        creditSettings($this->rudo, $form)->assertSessionHasErrors($field);

        expect(freshCustomer($this->rudo)->credit_enabled)->toBeFalse();
    })->with([
        'no limit' => [['limit' => ''], 'limit'],
        'a limit below zero' => [['limit' => '-5'], 'limit'],
        'too many decimals' => [['limit' => '1.005'], 'limit'],
        'a currency the business does not use' => [['currency' => 'EUR'], 'currency'],
        'too many days' => [['terms_days' => '400'], 'terms_days'],
        'days that are not a number' => [['terms_days' => 'soon'], 'terms_days'],
    ]);

    it('says why the limit is wrong, in words', function () {
        creditSettings($this->rudo, ['limit' => ''])->assertSessionHasErrors(['limit' => 'Enter the most this customer may owe, for example 50.00.']);
    });

    it('keeps the currency while anything is owed', function () {
        creditSettings($this->rudo);
        creditOpening($this->rudo);

        creditSettings($this->rudo, ['currency' => 'ZWG'])
            ->assertSessionHasErrors(['currency' => 'Rudo Chikwanha still owes USD 35.00. Bring the account to zero before changing its currency.']);
    });

    it('is audited without personal details', function () {
        creditSettings($this->rudo);

        $log = inBusiness($this->business, fn () => DB::table('audit_log')->where('action', 'credit.settings_changed')->get());
        expect($log)->toHaveCount(1)
            ->and($log->toJson())->not->toContain('Rudo')->not->toContain('772123456')
            ->and(json_decode((string) $log[0]->after, true))->toEqual(['enabled' => true, 'currency' => 'USD', 'limit_minor' => 5000, 'terms_days' => 30]);
    });
});

describe('payments (CRD-03)', function () {
    beforeEach(function () {
        creditSettings($this->rudo);
        creditOpening($this->rudo);
    });

    it('takes a payment in the account currency off what is owed', function () {
        creditPayment($this->rudo)->assertRedirect(route('business.customers.show', $this->rudo))->assertSessionHasNoErrors();

        expect(owedBy($this->rudo))->toBe(['USD' => 2500])
            ->and(inBusiness($this->business, fn () => AccountPayment::query()->sole()->only(['method', 'currency', 'amount_minor', 'account_minor'])))
            ->toBe(['method' => 'cash', 'currency' => 'USD', 'amount_minor' => 1000, 'account_minor' => 1000]);
    });

    it('converts a payment in another currency once, at today\'s rate, and keeps the rate', function () {
        inBusiness($this->business, fn () => app(SetExchangeRate::class)->handle(Business::query()->findOrFail($this->business->id), 'ZWG', null, BigDecimal::of('40'), null, true));
        app(TenantContext::class)->forget();

        creditPayment($this->rudo, ['currency' => 'ZWG', 'amount' => '400.00', 'method' => 'ecocash', 'reference' => 'MP2612.1430.A1'])->assertSessionHasNoErrors();

        expect(owedBy($this->rudo))->toBe(['USD' => 2500])
            ->and(inBusiness($this->business, fn () => AccountPayment::query()->sole()->only(['currency', 'amount_minor', 'rate', 'account_minor', 'reference'])))
            ->toBe(['currency' => 'ZWG', 'amount_minor' => 40000, 'rate' => '40.000000', 'account_minor' => 1000, 'reference' => 'MP2612.1430.A1']);
    });

    it('accepts paying more than is owed: the customer is then in credit', function () {
        creditPayment($this->rudo, ['amount' => '40.00'])->assertSessionHasNoErrors();

        expect(owedBy($this->rudo))->toBe(['USD' => -500]);
    });

    it('writes once when the same form is sent twice', function () {
        $key = (string) Str::uuid7();
        creditPayment($this->rudo, ['key' => $key]);
        creditPayment($this->rudo, ['key' => $key]);

        expect(owedBy($this->rudo))->toBe(['USD' => 2500]);
    });

    it('refuses a bad payment', function (array $form, string $field) {
        creditPayment($this->rudo, $form)->assertSessionHasErrors($field);

        expect(owedBy($this->rudo))->toBe(['USD' => 3500]);
    })->with([
        'no amount' => [['amount' => ''], 'amount'],
        'zero' => [['amount' => '0'], 'amount'],
        'a currency the business does not use' => [['currency' => 'EUR'], 'currency'],
        'a way the business does not take' => [['method' => 'cheque'], 'method'],
    ]);

    it('says so when there is no rate for the currency yet', function () {
        creditPayment($this->rudo, ['currency' => 'ZWG', 'amount' => '400.00'])
            ->assertSessionHasErrors(['currency' => 'Set today\'s rate for ZWG first.']);
    });

    it('is audited by currency and amount only, and shown in Activity', function () {
        creditPayment($this->rudo);

        $summaries = array_column($this->get(route('business.activity', ['area' => 'customers']))->viewData('page')['props']['entries'], 'summary');
        expect($summaries[0])->toBe('Recorded a payment of USD 10.00 from Rudo Chikwanha')
            ->and(inBusiness($this->business, fn () => DB::table('audit_log')->where('action', 'credit.payment_recorded')->get()->toJson()))
            ->not->toContain('Rudo')->not->toContain('772123456');
    });
});

describe('adjustments and opening balances (CRD-07)', function () {
    beforeEach(fn () => creditSettings($this->rudo));

    it('adjusts with a note, as a reversing entry', function () {
        creditAdjust($this->rudo, ['direction' => 'debit', 'amount' => '5.00', 'note' => 'Forgot the paint'])->assertSessionHasNoErrors();
        creditAdjust($this->rudo)->assertSessionHasNoErrors();

        expect(owedBy($this->rudo))->toBe(['USD' => 300])
            ->and(inBusiness($this->business, fn () => AccountEntry::query()->orderBy('amount_minor')->pluck('note', 'amount_minor')->all()))
            ->toBe([-200 => 'Charged twice for the cement', 500 => 'Forgot the paint']);
    });

    it('needs a note to adjust', function () {
        creditAdjust($this->rudo, ['note' => ''])->assertSessionHasErrors('note');
    });

    it('brings in the paper book\'s balance once, on its own date, due after the terms', function () {
        creditOpening($this->rudo)->assertSessionHasNoErrors();
        creditOpening($this->rudo, ['amount' => '99.00'])
            ->assertSessionHasErrors(['amount' => 'Rudo Chikwanha already has an opening balance. Put any difference right with an adjustment.']);

        $entry = inBusiness($this->business, fn () => AccountEntry::query()->sole());
        expect(owedBy($this->rudo))->toBe(['USD' => 3500])
            ->and($entry->kind->value)->toBe('opening_balance')
            ->and($entry->occurred_at->toIso8601String())->toBe('2026-10-31T22:00:00+00:00')
            ->and($entry->due_at?->toIso8601String())->toBe('2026-11-30T22:00:00+00:00');
    });

    it('refuses an opening balance dated in the future', function () {
        $this->travelTo('2026-12-14T10:00:00+02:00');

        creditOpening($this->rudo, ['on' => '2026-12-15'])->assertSessionHasErrors('on');
    });

    it('needs credit turned on first', function () {
        creditSettings($this->rudo, ['enabled' => false]);
        $simba = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(new CustomerData('Simba', '+263773000111'), false, null));
        app(TenantContext::class)->forget();

        creditOpening($simba)->assertSessionHasErrors(['amount' => 'Turn on credit for Simba first.']);
        creditPayment($simba)->assertSessionHasErrors(['amount' => 'Turn on credit for Simba first.']);
    });
});

describe('the customer page and rights', function () {
    it('shows the credit book card', function () {
        creditSettings($this->rudo);
        creditOpening($this->rudo);
        creditPayment($this->rudo);

        $this->get(route('business.customers.show', $this->rudo))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('credit.enabled', true)
            ->where('credit.currency', 'USD')
            ->where('credit.limit', ['currency' => 'USD', 'minor' => 5000, 'amount' => '50.00'])
            ->where('credit.terms_days', 30)
            ->where('credit.balance', ['currency' => 'USD', 'minor' => 2500, 'amount' => '25.00'])
            ->where('credit.available', ['currency' => 'USD', 'minor' => 2500, 'amount' => '25.00'])
            ->has('credit.entries', 2)
            ->where('credit.entries.0.kind', 'payment')
            ->where('credit.has_opening', true)
            ->where('credit.can_manage', true));
    });

    it('lets a manager manage credit and keeps out someone who only manages customers', function () {
        $manager = User::factory()->withTwoFactor()->create();
        addMember($this->business, $manager, SystemRole::Manager);
        $this->actingAs($manager);
        creditSettings($this->rudo)->assertSessionHasNoErrors();

        $clerk = stockPerson($this->business, [Permission::ManageCustomers]);
        $this->actingAs($clerk);
        creditPayment($this->rudo)->assertForbidden();
        creditSettings($this->rudo)->assertForbidden();
        $this->get(route('business.customers.show', $this->rudo))->assertInertia(fn (Assert $page) => $page->where('credit.can_manage', false));
    });

    it('gives cashiers the right to sell on account, and managers the right to go over the limit', function () {
        expect(SystemRole::Cashier->permissions())->toContain(Permission::SellOnAccount)->not->toContain(Permission::OverrideCreditLimit)
            ->and(SystemRole::Manager->permissions())->toContain(Permission::SellOnAccount, Permission::OverrideCreditLimit, Permission::ManageCredit);
    });

    it('does not touch another business\'s customer', function () {
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other);
        creditSettings($this->rudo)->assertNotFound();
        creditPayment($this->rudo)->assertNotFound();
    });
});

describe('erasing a customer with an account (CUS-05)', function () {
    it('refuses while anything is owed', function () {
        creditSettings($this->rudo);
        creditOpening($this->rudo);

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertSessionHasErrors(['confirm' => 'Rudo Chikwanha still owes USD 35.00 on account. Bring it to zero first.']);
    });

    it('refuses while the customer is in credit', function () {
        creditSettings($this->rudo);
        creditPayment($this->rudo);

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertSessionHasErrors('confirm');
    });

    it('erases once the account is at zero', function () {
        creditSettings($this->rudo);
        creditOpening($this->rudo);
        creditPayment($this->rudo, ['amount' => '35.00']);

        $this->post(route('business.customers.erase', $this->rudo), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertRedirect(route('business.customers.index'));
    });
});
