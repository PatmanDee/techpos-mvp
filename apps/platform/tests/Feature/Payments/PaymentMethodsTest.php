<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\SystemRole;
use App\Domain\Payments\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PAY-01, PAY-05 to PAY-09, ONB-09, ADR 0019: the payment methods a business
| takes. Built-in methods (cash, card, bank transfer, EcoCash, OneMoney,
| account and store credit) are turned on or off and given currencies and a
| reference, but never renamed or removed, because sync, FDMS and
| reconciliation rely on their keys. Custom methods are added, renamed and
| archived. Only cash gives change (ADR 0009).
*/

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-07 09:00', new DateTimeZone('Africa/Harare')));
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

function paymentMethod(string $key): PaymentMethod
{
    return inBusiness(test()->business, fn () => PaymentMethod::query()->where('key', $key)->sole());
}

function updateMethod(PaymentMethod $method, array $input): TestResponse
{
    return test()->put(route('business.payment-methods.update', $method), [
        'enabled' => $method->enabled,
        'currencies' => $method->currencies,
        'needs_reference' => $method->needs_reference,
        ...$input,
    ]);
}

function lastPaymentAudit(string $action): AuditLogEntry
{
    return inBusiness(test()->business, fn () => AuditLogEntry::query()->where('action', $action)->latest('created_at')->firstOrFail());
}

it('gives a new business the built-in methods, with cash in every currency it accepts', function () {
    $methods = inBusiness($this->business, fn () => PaymentMethod::query()->orderBy('position')->get());

    expect($methods->map(fn (PaymentMethod $m) => [$m->key?->value, $m->enabled, $m->currencies, $m->needs_reference])->all())->toBe([
        ['cash', true, ['USD', 'ZWG', 'ZAR'], false],
        ['card', true, ['USD', 'ZWG'], true],
        ['bank_transfer', true, ['USD', 'ZWG'], true],
        ['ecocash', true, ['USD', 'ZWG'], true],
        ['onemoney', false, ['USD', 'ZWG'], true],
        ['account', false, ['USD', 'ZWG'], false],
        ['store_credit', false, ['USD', 'ZWG'], false],
    ]);
});

it('lists the methods with what each can do', function () {
    $this->get(route('business.payment-methods.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/payment-methods/index')
            ->where('currencies', ['USD', 'ZWG', 'ZAR'])
            ->has('methods', 7)
            ->where('methods.0', [
                'id' => paymentMethod('cash')->id,
                'key' => 'cash',
                'name' => 'Cash',
                'kind' => 'cash',
                'enabled' => true,
                'currencies' => ['USD', 'ZWG', 'ZAR'],
                'needs_reference' => false,
                'checked' => false,
                'takes_reference' => false,
                'gives_change' => true,
                'has_fees' => false,
                'archived' => false,
                'prices' => [],
                'fees' => [],
            ])
            ->where('methods.3.name', 'EcoCash')
            ->where('methods.3.kind', 'electronic')
            ->where('methods.3.gives_change', false)
            ->where('methods.3.has_fees', true)
            ->where('methods.5.kind', 'account')
            ->where('methods.5.has_fees', false));
});

it('turns a method on, sets its currencies and whether it needs a reference, and audits only what changed', function () {
    updateMethod(paymentMethod('onemoney'), ['enabled' => true, 'currencies' => ['ZWG'], 'needs_reference' => false])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $onemoney = paymentMethod('onemoney');

    expect($onemoney->enabled)->toBeTrue()
        ->and($onemoney->currencies)->toBe(['ZWG'])
        ->and($onemoney->needs_reference)->toBeFalse()
        ->and(lastPaymentAudit('payment_method.updated')->before)->toEqual(['enabled' => false, 'currencies' => ['USD', 'ZWG'], 'needs_reference' => true])
        ->and(lastPaymentAudit('payment_method.updated')->after)->toEqual(['enabled' => true, 'currencies' => ['ZWG'], 'needs_reference' => false]);
});

it('writes nothing when nothing changed', function () {
    updateMethod(paymentMethod('card'), [])->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'payment_method.updated')->count()))->toBe(0);
});

it('keeps the currencies in the business\'s order', function () {
    updateMethod(paymentMethod('card'), ['currencies' => ['ZAR', 'USD']])->assertSessionHasNoErrors();

    expect(paymentMethod('card')->currencies)->toBe(['USD', 'ZAR']);
});

it('takes only currencies the business accepts, and at least one', function (array $currencies) {
    updateMethod(paymentMethod('card'), ['currencies' => $currencies])->assertSessionHasErrors('currencies');
})->with([
    'none' => [[]],
    'not accepted' => [['EUR']],
    'not a list' => [['USD' => true]],
]);

it('never asks for a reference on cash, account or store credit', function (string $key) {
    updateMethod(paymentMethod($key), ['needs_reference' => true])->assertSessionHasNoErrors();

    expect(paymentMethod($key)->needs_reference)->toBeFalse();
})->with(['cash', 'account', 'store_credit']);

it('keeps a built-in method\'s name', function () {
    updateMethod(paymentMethod('card'), ['name' => 'Swipe'])->assertSessionHasNoErrors();

    expect(paymentMethod('card')->name)->toBeNull();
});

it('keeps at least one method on', function () {
    foreach (['card', 'bank_transfer', 'ecocash'] as $key) {
        updateMethod(paymentMethod($key), ['enabled' => false])->assertSessionHasNoErrors();
    }

    updateMethod(paymentMethod('cash'), ['enabled' => false])->assertSessionHasErrors('enabled');

    expect(paymentMethod('cash')->enabled)->toBeTrue();
});

it('adds a custom method that never gives change, and audits it', function () {
    $this->post(route('business.payment-methods.store'), ['name' => 'InnBucks', 'currencies' => ['USD'], 'needs_reference' => true])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $custom = inBusiness($this->business, fn () => PaymentMethod::query()->whereNull('key')->sole());

    expect($custom->name)->toBe('InnBucks')
        ->and($custom->enabled)->toBeTrue()
        ->and($custom->currencies)->toBe(['USD'])
        ->and($custom->needs_reference)->toBeTrue()
        ->and($custom->position)->toBe(7)
        ->and($custom->givesChange())->toBeFalse()
        ->and(lastPaymentAudit('payment_method.created')->after)->toEqual(['name' => 'InnBucks', 'currencies' => ['USD'], 'needs_reference' => true]);
});

it('refuses a custom name already used, whatever the case, or a built-in name', function (string $name) {
    $this->post(route('business.payment-methods.store'), ['name' => 'InnBucks', 'currencies' => ['USD'], 'needs_reference' => false]);

    $this->post(route('business.payment-methods.store'), ['name' => $name, 'currencies' => ['USD'], 'needs_reference' => false])
        ->assertSessionHasErrors('name');
})->with(['innbucks', ' InnBucks ', 'Cash', 'ecocash']);

it('renames, archives and restores a custom method', function () {
    $this->post(route('business.payment-methods.store'), ['name' => 'Omari', 'currencies' => ['USD'], 'needs_reference' => false]);
    $custom = inBusiness($this->business, fn () => PaymentMethod::query()->whereNull('key')->sole());

    updateMethod($custom, ['name' => "O'mari"])->assertSessionHasNoErrors();
    expect(lastPaymentAudit('payment_method.updated')->after)->toEqual(['name' => "O'mari"]);

    $this->post(route('business.payment-methods.archive', $custom))->assertSessionHasNoErrors();
    expect(inBusiness($this->business, fn () => $custom->fresh()?->archived_at))->not->toBeNull();

    $this->post(route('business.payment-methods.restore', $custom))->assertSessionHasNoErrors();
    expect(inBusiness($this->business, fn () => $custom->fresh()?->archived_at))->toBeNull()
        ->and(lastPaymentAudit('payment_method.restored')->after)->toEqual(['name' => "O'mari"]);
});

it('never archives a built-in method', function () {
    $this->post(route('business.payment-methods.archive', paymentMethod('card')))->assertSessionHasErrors('method');

    expect(paymentMethod('card')->archived_at)->toBeNull();
});

it('shows one method with its rules', function () {
    $this->get(route('business.payment-methods.show', paymentMethod('ecocash')))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/payment-methods/show')
            ->where('method.key', 'ecocash')
            ->where('currencies', ['USD', 'ZWG', 'ZAR'])
            ->where('saleCurrencies', ['USD', 'ZWG'])
            ->where('imtt', ['USD' => '2', 'ZWG' => '1.5'])
            ->where('prices', [])
            ->where('fees', [])
            ->where('scheduled', [])
            ->where('history', []));
});

describe('access', function () {
    it('is for people with payments.manage, owners by default, not managers', function () {
        $manager = User::factory()->create();
        addMember($this->business, $manager, SystemRole::Manager);
        $card = paymentMethod('card');

        $this->actingAs($manager);
        $this->get(route('business.payment-methods.index'))->assertForbidden();
        updateMethod($card, ['enabled' => false])->assertForbidden();
    });

    it('may be given to a custom role', function () {
        $clerk = User::factory()->create();
        $membership = addMember($this->business, $clerk, SystemRole::Cashier);
        inBusiness($this->business, fn () => Role::query()->whereKey($membership->role_id)->update(['permissions' => ['backoffice.access', 'payments.manage']]));

        $this->actingAs($clerk);
        $this->get(route('business.payment-methods.index'))->assertOk();
    });

    it('needs a plan with Selling', function () {
        setLicence($this->business, ['plan_id' => plan('stock_only')->id]);

        $this->get(route('business.payment-methods.index'))->assertForbidden();
    });

    it('is read-only once the business is suspended', function () {
        setLicence($this->business, ['starts_on' => '2026-10-01', 'ends_on' => '2026-11-01', 'grace_days' => 7, 'is_trial' => false]);
        $card = paymentMethod('card');

        $this->from(route('business.payment-methods.index'));
        updateMethod($card, ['enabled' => false])->assertRedirect(route('business.payment-methods.index'));

        expect(paymentMethod('card')->enabled)->toBeTrue();
    });

    it('never shows another business\'s method', function () {
        $other = createBusiness('Other', 'OTH1');
        $card = inBusiness($other, fn () => PaymentMethod::query()->where('key', 'card')->sole());

        $this->get(route('business.payment-methods.show', $card))->assertNotFound();
        $this->put(route('business.payment-methods.update', $card), ['enabled' => false, 'currencies' => ['USD'], 'needs_reference' => false])->assertNotFound();
    });
});
