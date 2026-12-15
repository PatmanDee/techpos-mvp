<?php

use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Credit\CreditTerms;
use App\Domain\Currency\Actions\SetExchangeRate;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\Fakes\FakeBusinessMessageSender;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Stage 6 slice 3b, ADR 0033 (CRD-04, NOT-01, NOT-05): a customer's
| statement for any period, printed or saved as PDF from the browser: what
| they owed at the start, every entry with its receipt or reference and the
| running balance, what they owe at the end and how much of it is overdue.
| The statement and an overdue reminder can be sent to a customer who
| agreed to messages, through the bound sender, and are logged without the
| number or the text.
*/

beforeEach(function () {
    // "Today" for the payment, inside every period below.
    $this->travelTo('2026-12-14 12:30:00');
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [, $this->token] = syncDevice($this->business);
    $this->rudo = inBusiness($this->business, function () {
        $rudo = app(ManageCustomers::class)->create(new CustomerData('Rudo Chikwanha', '+263772123456'), true, null);
        app(UpdateCreditSettings::class)->handle($rudo, new CreditTerms(Money::ofMinor(5000, 'USD'), 30), null);

        return $rudo->refresh();
    });
    inBusiness($this->business, fn () => app(SetExchangeRate::class)->handle(Business::query()->findOrFail($this->business->id), 'ZWG', null, BigDecimal::of('26'), null, true));
    app(TenantContext::class)->forget();

    // USD 35 from the paper book on 1 November; USD 9.50 of bread on 27 November
    // (due 27 December), uploaded by the till; ZWG 130 (USD 5) paid by EcoCash today.
    $items = saleItems(
        sale: ['customer_id' => $this->rudo->id, 'receipt_number' => 'MBR1-POS1-000042'],
        tender: ['kind' => 'account', 'method' => 'account', 'currency' => 'USD', 'amount_minor' => 950, 'rate' => '1', 'in_sale_currency_minor' => 950],
    );
    upload(array_values(array_filter($items, fn (array $item): bool => $item['table'] !== 'sale_change_parts')), $this->token)->assertOk();
    app('auth')->forgetGuards();
    app(TenantContext::class)->forget();
    $this->actingAs($this->owner);

    $this->post(route('business.customers.credit.opening', $this->rudo), ['amount' => '35.00', 'on' => '2026-11-01'])->assertSessionHasNoErrors();
    $this->post(route('business.customers.credit.payment', $this->rudo), [
        'currency' => 'ZWG', 'amount' => '130.00', 'method' => 'ecocash', 'reference' => 'MP2612.1430.A1', 'key' => (string) Str::uuid7(),
    ])->assertSessionHasNoErrors();
});

/**
 * @return array{currency: string, minor: int, amount: string}
 */
function statementMoney(int $minor, string $currency = 'USD'): array
{
    return ['currency' => $currency, 'minor' => $minor, 'amount' => (string) Money::ofMinor($minor, $currency)->getAmount()];
}

/**
 * @return list<array<string, mixed>>
 */
function statementMessages(): array
{
    return inBusiness(test()->business, fn () => DB::table('business_messages')->orderBy('occurred_at')->get(['kind', 'channel', 'status'])
        ->map(fn (object $row): array => (array) $row)->all());
}

describe('the statement (CRD-04)', function () {
    it('lists every entry in the period with the running balance', function () {
        $this->get(route('business.customers.statement', ['customer' => $this->rudo, 'from' => '2026-11-01', 'to' => '2026-12-14']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('business/customers/statement')
            ->where('business.name', 'Mbare Hardware')
            ->where('customer.name', 'Rudo Chikwanha')
            ->where('customer.phone', '+263772123456')
            ->where('currency', 'USD')
            ->where('from', '2026-11-01')
            ->where('to', '2026-12-14')
            ->where('opening', statementMoney(0))
            ->has('lines', 3)
            ->where('lines.0.kind', 'opening_balance')
            ->where('lines.0.amount', statementMoney(3500))
            ->where('lines.0.balance', statementMoney(3500))
            ->where('lines.1.kind', 'sale_charge')
            ->where('lines.1.reference', 'MBR1-POS1-000042')
            ->where('lines.1.due_at', '2026-12-27T08:15:00+00:00')
            ->where('lines.1.balance', statementMoney(4450))
            ->where('lines.2.kind', 'payment')
            ->where('lines.2.reference', 'MP2612.1430.A1')
            ->where('lines.2.original', statementMoney(-13000, 'ZWG'))
            ->where('lines.2.amount', statementMoney(-500))
            ->where('lines.2.balance', statementMoney(3950))
            ->where('closing', statementMoney(3950))
            ->where('aging.days_0_30', statementMoney(950))
            ->where('aging.days_31_60', statementMoney(3000))
            ->where('aging.overdue', statementMoney(3000)));
    });

    it('starts from what was owed before the period', function () {
        $this->get(route('business.customers.statement', ['customer' => $this->rudo, 'from' => '2026-11-15', 'to' => '2026-11-30']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('opening', statementMoney(3500))
            ->has('lines', 1)
            ->where('closing', statementMoney(4450)));
    });

    it('covers this month to today unless asked', function () {
        $today = now('Africa/Harare');

        $this->get(route('business.customers.statement', $this->rudo))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('from', $today->copy()->startOfMonth()->toDateString())
            ->where('to', $today->toDateString()));
    });

    it('refuses a period that ends before it starts', function () {
        $this->get(route('business.customers.statement', ['customer' => $this->rudo, 'from' => '2026-12-14', 'to' => '2026-12-01']))
            ->assertSessionHasErrors(['to' => 'Choose an end on or after the start.']);
    });

    it('has none for a customer without credit', function () {
        $simba = inBusiness($this->business, fn () => app(ManageCustomers::class)->create(new CustomerData('Simba Ncube', '+263772000111'), true, null));
        app(TenantContext::class)->forget();

        $this->get(route('business.customers.statement', $simba))->assertNotFound();
    });

    it('is for people who manage customers or see reports, in their own business', function () {
        $this->actingAs(stockPerson($this->business, [Permission::AdjustStock]));
        $this->get(route('business.customers.statement', $this->rudo))->assertForbidden();

        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);
        $this->actingAs($other);
        $this->get(route('business.customers.statement', $this->rudo))->assertNotFound();
    });
});

describe('sending it (NOT-01)', function () {
    it('sends the statement and logs it without the number or the text', function () {
        $fake = new FakeBusinessMessageSender;
        app()->instance(SendsBusinessMessages::class, $fake);

        $this->post(route('business.customers.messages.statement', $this->rudo), ['key' => (string) Str::uuid7()])
            ->assertRedirect(route('business.customers.show', $this->rudo));

        expect($fake->sent)->toHaveCount(1)
            ->and($fake->sent[0]->text)->toBe('Hello Rudo Chikwanha. Your account at Mbare Hardware: you owe USD 39.50, of which USD 30.00 is overdue.')
            ->and(statementMessages())->toBe([['kind' => 'account_statement', 'channel' => 'whatsapp', 'status' => 'sent']]);
    });

    it('sends a reminder of what is overdue', function () {
        $fake = new FakeBusinessMessageSender;
        app()->instance(SendsBusinessMessages::class, $fake);

        $this->post(route('business.customers.messages.reminder', $this->rudo), ['key' => (string) Str::uuid7()])->assertRedirect();

        expect($fake->sent[0]->text)->toBe('Hello Rudo Chikwanha. A reminder from Mbare Hardware: USD 30.00 on your account is overdue. Please pay when you can. Thank you.')
            ->and(statementMessages()[0]['kind'])->toBe('account_reminder');
    });

    it('has no reminder to send when nothing is overdue', function () {
        $this->post(route('business.customers.credit.payment', $this->rudo), [
            'currency' => 'USD', 'amount' => '30.00', 'method' => 'cash', 'key' => (string) Str::uuid7(),
        ])->assertSessionHasNoErrors();

        $this->post(route('business.customers.messages.reminder', $this->rudo), ['key' => (string) Str::uuid7()])
            ->assertSessionHasErrors(['key' => 'Nothing on Rudo Chikwanha\'s account is overdue.']);
        expect(statementMessages())->toBe([]);
    });

    it('says when they are paid ahead or owe nothing', function () {
        $fake = new FakeBusinessMessageSender;
        app()->instance(SendsBusinessMessages::class, $fake);
        $pay = fn (string $amount) => $this->post(route('business.customers.credit.payment', $this->rudo), [
            'currency' => 'USD', 'amount' => $amount, 'method' => 'cash', 'key' => (string) Str::uuid7(),
        ])->assertSessionHasNoErrors();

        $pay('39.50');
        $this->post(route('business.customers.messages.statement', $this->rudo), ['key' => (string) Str::uuid7()]);
        $pay('2.00');
        $this->post(route('business.customers.messages.statement', $this->rudo), ['key' => (string) Str::uuid7()]);

        expect($fake->sent[0]->text)->toBe('Hello Rudo Chikwanha. Your account at Mbare Hardware is settled: nothing is owed. Thank you.')
            ->and($fake->sent[1]->text)->toBe('Hello Rudo Chikwanha. Your account at Mbare Hardware is USD 2.00 in credit.');
    });

    it('sends only to a customer who agreed to messages', function () {
        inBusiness($this->business, fn () => Customer::query()->whereKey($this->rudo->id)->update(['consents_messages' => false]));
        app(TenantContext::class)->forget();

        $this->post(route('business.customers.messages.statement', $this->rudo), ['key' => (string) Str::uuid7()])->assertSessionHasErrors('key');
        expect(statementMessages())->toBe([]);
    });

    it('offers sending on the statement only when the customer can be messaged', function () {
        $this->get(route('business.customers.statement', $this->rudo))->assertInertia(fn (Assert $page) => $page->where('can_message', true));
    });
});
