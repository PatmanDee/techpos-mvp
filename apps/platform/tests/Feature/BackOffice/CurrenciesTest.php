<?php

use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| CUR-01, ADR 0002: the currencies a business accepts, whether sales may be
| priced in each, and the smallest cash denomination it handles (the unit
| cash change is rounded to). The base currency is always enabled and
| priced in. Amounts travel as decimal strings, never floats.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

function currencyRow(string $code): ?BusinessCurrency
{
    return inBusiness(test()->business, fn () => BusinessCurrency::query()->where('currency', $code)->first());
}

it('lists the currencies on offer and how each is set up', function () {
    $this->get(route('business.currencies.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/currencies')
            ->where('currencies', [
                ['code' => 'USD', 'enabled' => true, 'is_base' => true, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest', 'denominations' => ['100.00', '50.00', '20.00', '10.00', '5.00', '2.00', '1.00'], 'variance_threshold' => '1.00'],
                ['code' => 'ZWG', 'enabled' => true, 'is_base' => false, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest', 'denominations' => ['200.00', '100.00', '50.00', '20.00', '10.00', '5.00', '2.00', '1.00'], 'variance_threshold' => '25.00'],
                ['code' => 'ZAR', 'enabled' => true, 'is_base' => false, 'priced_in' => false, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest', 'denominations' => ['200.00', '100.00', '50.00', '20.00', '10.00', '5.00', '2.00', '1.00'], 'variance_threshold' => '20.00'],
            ]));
});

it('changes the priced-in flag and the smallest cash denomination', function () {
    $this->put(route('business.currencies.update', 'ZAR'), ['enabled' => true, 'priced_in' => true, 'smallest_cash' => '0.50'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.currencies.index'));

    expect(currencyRow('ZAR'))
        ->is_transaction_currency->toBeTrue()
        ->smallest_cash_minor->toBe(50)
        ->and(audited($this->business, 'currency.updated'))
        ->before->toEqual(['priced_in' => false, 'smallest_cash_minor' => 100, 'price_step_minor' => null, 'price_rounding' => 'nearest', 'cash_denominations' => null, 'variance_threshold_minor' => null])
        ->after->toEqual(['priced_in' => true, 'smallest_cash_minor' => 50, 'price_step_minor' => null, 'price_rounding' => 'nearest', 'cash_denominations' => null, 'variance_threshold_minor' => null]);
});

it('records that no cash is handled when the denomination is left empty', function () {
    $this->put(route('business.currencies.update', 'ZWG'), ['enabled' => true, 'priced_in' => true, 'smallest_cash' => null])
        ->assertSessionHasNoErrors();

    expect(currencyRow('ZWG')->smallest_cash_minor)->toBeNull();
});

it('disables a currency and enables it again', function () {
    $this->put(route('business.currencies.update', 'ZAR'), ['enabled' => false, 'priced_in' => false, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest'])
        ->assertSessionHasNoErrors();

    expect(currencyRow('ZAR')->archived_at)->not->toBeNull()
        ->and(audited($this->business, 'currency.disabled')->after)->toEqual(['currency' => 'ZAR']);

    $this->get(route('business.currencies.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('currencies.2', ['code' => 'ZAR', 'enabled' => false, 'is_base' => false, 'priced_in' => false, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest', 'denominations' => ['200.00', '100.00', '50.00', '20.00', '10.00', '5.00', '2.00', '1.00'], 'variance_threshold' => '20.00']));

    $this->put(route('business.currencies.update', 'ZAR'), ['enabled' => true, 'priced_in' => false, 'smallest_cash' => '5.00'])
        ->assertSessionHasNoErrors();

    expect(currencyRow('ZAR'))
        ->archived_at->toBeNull()
        ->smallest_cash_minor->toBe(500)
        ->and(audited($this->business, 'currency.enabled')->after)->toEqual(['currency' => 'ZAR', 'priced_in' => false, 'smallest_cash_minor' => 500, 'price_step_minor' => null, 'price_rounding' => 'nearest', 'cash_denominations' => null, 'variance_threshold_minor' => null]);
});

it('keeps the base currency enabled and priced in', function (array $input) {
    $this->put(route('business.currencies.update', 'USD'), $input)->assertSessionHasErrors('currency');

    expect(currencyRow('USD'))->archived_at->toBeNull()->is_transaction_currency->toBeTrue();
})->with([
    'disabled' => [['enabled' => false, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest']],
    'not priced in' => [['enabled' => true, 'priced_in' => false, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest']],
]);

it('refuses a denomination the currency cannot hold', function (mixed $amount) {
    $this->put(route('business.currencies.update', 'ZWG'), ['enabled' => true, 'priced_in' => true, 'smallest_cash' => $amount])
        ->assertSessionHasErrors('smallest_cash');
})->with(['0', '-1', '0.001', 'abc', '1e3', '0.5.0']);

it('offers only the supported currencies', function () {
    $this->put(route('business.currencies.update', 'EUR'), ['enabled' => true, 'priced_in' => false, 'smallest_cash' => '1.00', 'price_step' => null, 'price_rounding' => 'nearest'])
        ->assertNotFound();
});

it('is only for people who manage settings', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);
    $this->actingAs($manager);

    $this->get(route('business.currencies.index'))->assertForbidden();
    $this->put(route('business.currencies.update', 'ZAR'), ['enabled' => false, 'priced_in' => false, 'smallest_cash' => null])->assertForbidden();
});

it('changes only the current business', function () {
    $other = createBusiness('Other', 'OTH1');

    $this->put(route('business.currencies.update', 'ZAR'), ['enabled' => false, 'priced_in' => false, 'smallest_cash' => null]);

    expect(inBusiness($other, fn () => BusinessCurrency::query()->where('currency', 'ZAR')->sole()->archived_at))->toBeNull();
});
