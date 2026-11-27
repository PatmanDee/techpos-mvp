<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ONB-02 to ONB-05: business details (with TIN and VAT number checks for
| VAT-registered businesses), currencies and the first store.
*/

beforeEach(function () {
    $this->user = User::factory()->withTwoFactor()->create();
    $this->actingAs($this->user);
});

function onboarding(array $overrides = []): array
{
    return array_merge([
        'name' => 'Mbare Hardware (Pvt) Ltd',
        'trading_name' => 'Mbare Hardware',
        'address' => '12 Ardbennie Road, Mbare, Harare',
        'business_type' => 'hardware',
        'vat_registered' => false,
        'base_currency' => 'USD',
        'currencies' => ['USD', 'ZWG', 'ZAR'],
        'store_name' => 'Mbare shop',
        'store_code' => 'MBR1',
    ], $overrides);
}

it('shows the onboarding form with its choices', function () {
    $this->get(route('onboarding.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('onboarding/create')
            ->has('businessTypes', 7)
            ->where('businessTypes.0', ['value' => 'grocery', 'label' => 'Grocery'])
            ->where('currencies', ['USD', 'ZWG', 'ZAR'])
            ->where('baseCurrencies', ['USD', 'ZWG'])
            ->where('tinDigits', 10)
            ->where('vatNumberDigits', 9));
});

it('creates the business, makes the person its owner and opens it', function () {
    $this->post(route('onboarding.store'), onboarding())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));

    $business = Business::query()->sole();

    expect($business)
        ->name->toBe('Mbare Hardware (Pvt) Ltd')
        ->trading_name->toBe('Mbare Hardware')
        ->business_type->value->toBe('hardware')
        ->vat_registered->toBeFalse()
        ->tin->toBeNull()
        ->base_currency->toBe('USD')
        ->and(session('current_business_id'))->toBe($business->id);

    inBusiness($business);

    expect(Store::query()->sole())->name->toBe('Mbare shop')->code->toBe('MBR1')
        ->and(Membership::query()->with('role')->sole())
        ->user_id->toBe($this->user->id)
        ->role->key->toBe(SystemRole::Owner)
        ->and(AuditLogEntry::query()->sole())
        ->action->toBe('business.created')
        ->actor_user_id->toBe($this->user->id);

    app(TenantContext::class)->forget();

    $this->get(route('dashboard'))->assertOk();
});

it('stores the TIN and VAT number of a VAT-registered business, ignoring spaces and dashes', function () {
    $this->post(route('onboarding.store'), onboarding([
        'vat_registered' => true,
        'tin' => '20-0012 3456',
        'vat_number' => '220 123 456',
    ]))->assertSessionHasNoErrors();

    expect(Business::query()->sole())
        ->vat_registered->toBeTrue()
        ->tin->toBe('2000123456')
        ->vat_number->toBe('220123456');
});

it('refuses a badly formed TIN or VAT number', function (array $input, string $field) {
    $this->post(route('onboarding.store'), onboarding(['vat_registered' => true, 'tin' => '2000123456', 'vat_number' => '220123456', ...$input]))
        ->assertSessionHasErrors($field);

    expect(Business::query()->count())->toBe(0);
})->with([
    'TIN too short' => [['tin' => '200012345'], 'tin'],
    'TIN too long' => [['tin' => '20001234567'], 'tin'],
    'TIN with letters' => [['tin' => '20001234AB'], 'tin'],
    'TIN missing' => [['tin' => ''], 'tin'],
    'VAT number too short' => [['vat_number' => '22012345'], 'vat_number'],
    'VAT number too long' => [['vat_number' => '2201234567'], 'vat_number'],
    'VAT number with letters' => [['vat_number' => '22012345X'], 'vat_number'],
    'VAT number missing' => [['vat_number' => null], 'vat_number'],
]);

it('follows the configured number lengths', function () {
    config(['pos.tax_ids.tin_digits' => 8, 'pos.tax_ids.vat_number_digits' => 8]);

    $this->post(route('onboarding.store'), onboarding(['vat_registered' => true, 'tin' => '20001234', 'vat_number' => '22012345']))
        ->assertSessionHasNoErrors();
});

it('does not ask for or keep tax numbers when the business is not VAT-registered', function () {
    $this->post(route('onboarding.store'), onboarding(['tin' => 'whatever', 'vat_number' => '1']))
        ->assertSessionHasNoErrors();

    expect(Business::query()->sole())->tin->toBeNull()->vat_number->toBeNull();
});

it('enables the chosen currencies, base currency first', function () {
    $this->post(route('onboarding.store'), onboarding(['base_currency' => 'ZWG', 'currencies' => ['USD', 'ZWG']]))
        ->assertSessionHasNoErrors();

    inBusiness(Business::query()->sole());

    expect(BusinessCurrency::query()->orderBy('position')->get()
        ->map(fn ($c) => [$c->currency, $c->is_transaction_currency])->all())
        ->toBe([['ZWG', true], ['USD', true]]);
});

it('allows trading in a single currency (CUR-11)', function () {
    $this->post(route('onboarding.store'), onboarding(['currencies' => ['USD']]))
        ->assertSessionHasNoErrors();

    inBusiness(Business::query()->sole());

    expect(BusinessCurrency::query()->pluck('currency')->all())->toBe(['USD']);
});

it('refuses invalid details', function (array $input, string $field) {
    $this->post(route('onboarding.store'), onboarding($input))->assertSessionHasErrors($field);

    expect(Business::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'unknown business type' => [['business_type' => 'casino'], 'business_type'],
    'base currency that cannot price sales' => [['base_currency' => 'ZAR'], 'base_currency'],
    'base currency not enabled' => [['base_currency' => 'ZWG', 'currencies' => ['USD']], 'currencies'],
    'unknown currency' => [['currencies' => ['USD', 'BTC']], 'currencies.1'],
    'no store name' => [['store_name' => ''], 'store_name'],
    'store code with symbols' => [['store_code' => 'HRE-1'], 'store_code'],
    'store code too long' => [['store_code' => 'HARARE123'], 'store_code'],
]);

it('accepts a store code typed in lowercase', function () {
    $this->post(route('onboarding.store'), onboarding(['store_code' => 'mbr1']))->assertSessionHasNoErrors();

    inBusiness(Business::query()->sole());

    expect(Store::query()->sole()->code)->toBe('MBR1');
});

it('lets a person add a second business, which becomes the current one', function () {
    $first = createBusiness('First shop', 'ONE1', $this->user);

    $this->post(route('onboarding.store'), onboarding(['name' => 'Second shop', 'trading_name' => null]))->assertRedirect(route('dashboard'));

    expect(session('current_business_id'))->not->toBe($first->id);

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.business.name', 'Second shop'));
});

it('is closed to guests', function () {
    $this->post(route('logout'));

    $this->get(route('onboarding.create'))->assertRedirect(route('login'));
    $this->post(route('onboarding.store'), onboarding())->assertRedirect(route('login'));
});
