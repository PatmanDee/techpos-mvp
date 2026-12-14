<?php

use App\Domain\Credit\AccountEntryKind;
use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\AccountPost;
use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Credit\CreditTerms;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Stage 6 slice 3b, ADR 0033 (CRD-06): the credit book report. What every
| customer owes as at the end of a Harare day, by age: payments clear the
| oldest charges first, what is left falls in 0–30, 31–60, 61–90 or 90+
| days, and what is past its due date is overdue. Per account currency,
| never converted. On screen and as CSV.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->rudo = agingCustomer('Rudo Chikwanha', '+263772123456', 'USD', 5000);
    $this->simba = agingCustomer('Simba Ncube', '+263772000111', 'ZWG', 100000);
    $this->chipo = agingCustomer('Chipo Dube', '+263772000222', 'USD', 5000);

    // Rudo: USD 40 from August (due 31 August), USD 20 from 20 November, USD 30 paid on 1 December.
    agingEntry($this->rudo, AccountEntryKind::SaleCharge, 4000, '2026-08-01 10:00', '2026-08-31 10:00');
    agingEntry($this->rudo, AccountEntryKind::SaleCharge, 2000, '2026-11-20 10:00', '2026-12-20 10:00');
    agingEntry($this->rudo, AccountEntryKind::Payment, -3000, '2026-12-01 10:00');
    // Simba: ZWG 500 from 1 October, due 31 October.
    agingEntry($this->simba, AccountEntryKind::SaleCharge, 50000, '2026-10-01 10:00', '2026-10-31 10:00', 'ZWG');
    // Chipo: paid USD 5 ahead.
    agingEntry($this->chipo, AccountEntryKind::Payment, -500, '2026-12-02 10:00');

    $this->actingAs($this->owner);
});

function agingCustomer(string $name, string $phone, string $currency, int $limitMinor): Customer
{
    $customer = inBusiness(test()->business, function () use ($name, $phone, $currency, $limitMinor) {
        $customer = app(ManageCustomers::class)->create(new CustomerData($name, $phone), true, null);
        app(UpdateCreditSettings::class)->handle($customer, new CreditTerms(Money::ofMinor($limitMinor, $currency), 30), null);

        return $customer->refresh();
    });
    app(TenantContext::class)->forget();

    return $customer;
}

/**
 * An entry as the till or back office would have written it; times are Harare's.
 */
function agingEntry(Customer $customer, AccountEntryKind $kind, int $minor, string $at, ?string $due = null, string $currency = 'USD'): void
{
    inBusiness(test()->business, function () use ($customer, $kind, $minor, $at, $due, $currency) {
        $id = (string) Str::uuid7();
        app(AccountLedger::class)->post(new AccountPost(
            customerId: $customer->id,
            amount: Money::ofMinor($minor, $currency),
            original: Money::ofMinor($minor, $currency),
            kind: $kind,
            sourceType: 'adjustment',
            sourceId: $id,
            sourceLineId: $id,
            occurredAt: CarbonImmutable::parse($at, 'Africa/Harare'),
            dueAt: $due === null ? null : CarbonImmutable::parse($due, 'Africa/Harare'),
        ));
    });
    app(TenantContext::class)->forget();
}

/**
 * @return array{currency: string, minor: int, amount: string}
 */
function agingMoney(string $currency, int $minor): array
{
    return ['currency' => $currency, 'minor' => $minor, 'amount' => (string) Money::ofMinor($minor, $currency)->getAmount()];
}

describe('the report (CRD-06)', function () {
    it('ages what each customer owes, oldest charges cleared first', function () {
        $this->get(route('business.credit-book.index', ['as_at' => '2026-12-14']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('business/credit-book/index')
            ->where('as_at', '2026-12-14')
            ->has('customers.data', 3)
            ->where('customers.data.0.name', 'Chipo Dube')
            ->where('customers.data.0.balance', agingMoney('USD', -500))
            ->where('customers.data.0.unapplied', agingMoney('USD', 500))
            ->where('customers.data.1.name', 'Rudo Chikwanha')
            ->where('customers.data.1.balance', agingMoney('USD', 3000))
            ->where('customers.data.1.days_0_30', agingMoney('USD', 2000))
            ->where('customers.data.1.days_90_plus', agingMoney('USD', 1000))
            ->where('customers.data.1.overdue', agingMoney('USD', 1000))
            ->where('customers.data.2.name', 'Simba Ncube')
            ->where('customers.data.2.days_61_90', agingMoney('ZWG', 50000))
            ->where('customers.data.2.overdue', agingMoney('ZWG', 50000))
            ->has('totals', 2)
            ->where('totals.0.currency', 'USD')
            ->where('totals.0.owed', agingMoney('USD', 3000))
            ->where('totals.0.in_credit', agingMoney('USD', 500))
            ->where('totals.0.overdue', agingMoney('USD', 1000))
            ->where('totals.0.days_90_plus', agingMoney('USD', 1000))
            ->where('totals.0.customers', 2)
            ->where('totals.1.currency', 'ZWG')
            ->where('totals.1.owed', agingMoney('ZWG', 50000)));
    });

    it('shows a past day from what had happened by its end', function () {
        $this->get(route('business.credit-book.index', ['as_at' => '2026-11-30']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('customers.data', 2)
            ->where('customers.data.0.name', 'Rudo Chikwanha')
            ->where('customers.data.0.balance', agingMoney('USD', 6000))
            ->where('customers.data.0.days_90_plus', agingMoney('USD', 4000))
            ->where('customers.data.0.days_0_30', agingMoney('USD', 2000))
            ->where('customers.data.0.overdue', agingMoney('USD', 4000)));
    });

    it('leaves out a customer whose account is settled', function () {
        agingEntry($this->simba, AccountEntryKind::Payment, -50000, '2026-12-03 10:00', null, 'ZWG');

        $this->get(route('business.credit-book.index', ['as_at' => '2026-12-14']))->assertInertia(fn (Assert $page) => $page
            ->has('customers.data', 2)
            ->has('totals', 1));
    });

    it('marks a customer over their limit', function () {
        agingEntry($this->rudo, AccountEntryKind::SaleCharge, 4000, '2026-12-10 10:00', '2027-01-09 10:00');

        $this->get(route('business.credit-book.index', ['as_at' => '2026-12-14']))->assertInertia(fn (Assert $page) => $page
            ->where('customers.data.1.over_limit', true)
            ->where('customers.data.2.over_limit', false));
    });

    it('refuses a date that is not one', function () {
        $this->get(route('business.credit-book.index', ['as_at' => '14/12/2026']))->assertSessionHasErrors(['as_at' => 'Choose a date, for example 2026-12-14.']);
    });

    it('downloads the report as CSV, names kept as text', function () {
        agingEntry(agingCustomer('=Tendai', '+263772000333', 'USD', 5000), AccountEntryKind::SaleCharge, 100, '2026-12-10 10:00', '2027-01-09 10:00');

        $csv = $this->get(route('business.credit-book.export', ['as_at' => '2026-12-14']))->assertOk()->streamedContent();
        $lines = explode("\n", trim($csv));

        expect($lines[0])->toBe('Customer,"Mobile number",Currency,Balance,"0-30 days","31-60 days","61-90 days","Over 90 days",Overdue')
            ->and($lines)->toContain('"Rudo Chikwanha",+263772123456,USD,30.00,20.00,0.00,0.00,10.00,10.00')
            ->and($lines)->toContain('"Simba Ncube",+263772000111,ZWG,500.00,0.00,0.00,500.00,0.00,500.00')
            ->and($lines)->toContain('"Chipo Dube",+263772000222,USD,-5.00,0.00,0.00,0.00,0.00,0.00')
            ->and($lines)->toContain("'=Tendai,+263772000333,USD,1.00,1.00,0.00,0.00,0.00,0.00");
    });
});

describe('who may see it', function () {
    it('is for people who manage customers or see reports', function () {
        $this->actingAs(stockPerson($this->business, [Permission::ViewReports]));
        $this->get(route('business.credit-book.index'))->assertOk();

        $this->actingAs(stockPerson($this->business, [Permission::AdjustStock], 'Farai Banda'));
        $this->get(route('business.credit-book.index'))->assertForbidden();
        $this->get(route('business.credit-book.export'))->assertForbidden();
    });

    it('never shows another business\'s accounts', function () {
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);
        $this->actingAs($other);

        $this->get(route('business.credit-book.index', ['as_at' => '2026-12-14']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 0)->has('totals', 0));
    });
});
