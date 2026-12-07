<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Currency\CurrentRates;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| CUR-02, ADR 0018: the shop's exchange rates. One rate per currency for the
| business, which a shop may override; each is "units per 1 base unit",
| up to 6 decimals, never a float. A rate takes effect now or at a later
| time, and is never edited: a new rate is a new row. RBZ reference rates
| come later.
*/

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-07 09:00', new DateTimeZone('Africa/Harare')));
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->main = inBusiness($this->business, fn () => Store::query()->sole());
    $this->actingAs($this->owner);
});

function setRate(array $input): TestResponse
{
    return test()->post(route('business.exchange-rates.store'), [
        'store_id' => null,
        'effective_at' => null,
        'confirmed' => false,
        ...$input,
    ]);
}

/**
 * @return array<string, string>
 */
function ratesNow(?string $storeId = null): array
{
    return inBusiness(test()->business, fn () => array_map(
        fn ($rate) => (string) $rate,
        app(CurrentRates::class)->for($storeId)->all(),
    ));
}

/**
 * The newest rate audit entry. Tests move the clock a minute between saves.
 */
function lastRateAudit(): AuditLogEntry
{
    return inBusiness(test()->business, fn () => AuditLogEntry::query()->where('action', 'exchange_rate.set')->latest('created_at')->firstOrFail());
}

function secondShop(): Store
{
    return inBusiness(test()->business, fn () => Store::query()->create(['name' => 'Second', 'code' => 'MBR2']));
}

it('lists the currencies that need a rate, with none set yet', function () {
    $this->get(route('business.exchange-rates.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/exchange-rates')
            ->where('baseCurrency', 'USD')
            ->where('currencies', ['ZWG', 'ZAR'])
            ->where('shops', [['id' => $this->main->id, 'name' => 'Main shop', 'code' => 'MBR1']])
            ->where('current', [])
            ->where('scheduled', [])
            ->where('history', []));
});

it('sets a rate for the whole business, in force at once', function () {
    setRate(['currency' => 'ZWG', 'rate' => '26.75'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.exchange-rates.index'));

    expect(ratesNow())->toBe(['ZWG' => '26.75'])
        ->and(lastRateAudit()->after)->toEqual([
            'currency' => 'ZWG',
            'shop' => null,
            'rate' => '26.75',
            'effective_at' => '2026-12-07T07:00:00+00:00',
            'scheduled' => false,
        ]);

    $this->get(route('business.exchange-rates.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('current', [[
                'currency' => 'ZWG', 'shop_id' => null, 'rate' => '26.75', 'since' => '2026-12-07T07:00:00+00:00',
            ]])
            ->where('history.0.rate', '26.75')
            ->where('history.0.by', $this->owner->name));
});

it('keeps up to six decimal places exactly', function () {
    setRate(['currency' => 'ZWG', 'rate' => '26.123456'])->assertSessionHasNoErrors();

    expect(ratesNow())->toBe(['ZWG' => '26.123456']);
});

it('refuses a rate that is not a positive amount with up to six decimals', function (mixed $rate) {
    setRate(['currency' => 'ZWG', 'rate' => $rate])->assertSessionHasErrors('rate');

    expect(inBusiness($this->business, fn () => ExchangeRate::query()->count()))->toBe(0);
})->with(['0', '0.000000', '-1', '1.1234567', 'abc', '1e3', '', null, 26.75, '1234567890123']);

it('sets rates only for the other currencies the business accepts', function (string $currency) {
    inBusiness($this->business, fn () => $this->business->currencies()->where('currency', 'ZAR')->update(['archived_at' => now()]));

    setRate(['currency' => $currency, 'rate' => '20'])->assertSessionHasErrors('currency');
})->with(['USD', 'ZAR', 'EUR']);

it('replaces a rate with a new one and keeps the old one', function () {
    setRate(['currency' => 'ZWG', 'rate' => '26.75']);
    $this->travel(1)->minutes();
    setRate(['currency' => 'ZWG', 'rate' => '27'])->assertSessionHasNoErrors();

    expect(ratesNow())->toBe(['ZWG' => '27'])
        ->and(inBusiness($this->business, fn () => ExchangeRate::query()->orderBy('created_at')->pluck('rate')->map(fn ($rate) => (string) $rate)->all()))
        ->toBe(['26.750000', '27.000000']);
});

it('finds the rate in force at a moment given in Harare time', function () {
    setRate(['currency' => 'ZWG', 'rate' => '26.75']);
    $this->travel(1)->minutes();
    setRate(['currency' => 'ZWG', 'rate' => '28', 'effective_at' => '2026-12-08T08:00']);

    $at = fn (string $time) => inBusiness($this->business, fn () => (string) app(CurrentRates::class)
        ->for(null, CarbonImmutable::parse($time, 'Africa/Harare'))->all()['ZWG']);

    expect($at('2026-12-08 07:59'))->toBe('26.75')
        ->and($at('2026-12-08 08:00'))->toBe('28');
});

it('schedules a rate for a later time in Harare', function () {
    setRate(['currency' => 'ZWG', 'rate' => '26.75']);
    $this->travel(1)->minutes();
    setRate(['currency' => 'ZWG', 'rate' => '28', 'effective_at' => '2026-12-08T08:00'])->assertSessionHasNoErrors();

    expect(ratesNow())->toBe(['ZWG' => '26.75'])
        ->and(lastRateAudit()->after)
        ->toMatchArray(['rate' => '28', 'effective_at' => '2026-12-08T06:00:00+00:00', 'scheduled' => true]);

    $this->get(route('business.exchange-rates.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('scheduled', [['currency' => 'ZWG', 'shop_id' => null, 'rate' => '28', 'at' => '2026-12-08T06:00:00+00:00']]));

    $this->travelTo(new DateTimeImmutable('2026-12-08 08:00', new DateTimeZone('Africa/Harare')));

    expect(ratesNow())->toBe(['ZWG' => '28']);
});

it('replaces a scheduled rate with another for the same time', function () {
    setRate(['currency' => 'ZWG', 'rate' => '28', 'effective_at' => '2026-12-08T08:00']);
    setRate(['currency' => 'ZWG', 'rate' => '27.5', 'effective_at' => '2026-12-08T08:00']);

    $this->travelTo(new DateTimeImmutable('2026-12-08 09:00', new DateTimeZone('Africa/Harare')));

    expect(ratesNow())->toBe(['ZWG' => '27.5']);
});

it('refuses a scheduled time in the past or more than 90 days ahead', function (string $at) {
    setRate(['currency' => 'ZWG', 'rate' => '28', 'effective_at' => $at])->assertSessionHasErrors('effective_at');
})->with(['2026-12-07T08:59', '2027-03-08T09:01', 'tomorrow', '2026-13-01T08:00']);

it('lets a shop override the business rate, and go back to it', function () {
    $second = secondShop();

    setRate(['currency' => 'ZWG', 'rate' => '26.75']);
    $this->travel(1)->minutes();
    setRate(['currency' => 'ZWG', 'rate' => '27.5', 'store_id' => $second->id])->assertSessionHasNoErrors();

    expect(ratesNow($second->id))->toBe(['ZWG' => '27.5'])
        ->and(ratesNow($this->main->id))->toBe(['ZWG' => '26.75'])
        ->and(ratesNow())->toBe(['ZWG' => '26.75'])
        ->and(lastRateAudit()->after)->toMatchArray(['shop' => 'MBR2', 'rate' => '27.5']);

    $this->travel(1)->minutes();
    setRate(['currency' => 'ZWG', 'rate' => null, 'store_id' => $second->id])->assertSessionHasNoErrors();

    expect(ratesNow($second->id))->toBe(['ZWG' => '26.75'])
        ->and(lastRateAudit()->after)->toMatchArray(['shop' => 'MBR2', 'rate' => null]);
});

it('keeps a shop override when the business rate changes later', function () {
    $second = secondShop();

    setRate(['currency' => 'ZWG', 'rate' => '27.5', 'store_id' => $second->id]);
    $this->travel(1)->minutes();
    setRate(['currency' => 'ZWG', 'rate' => '26.75']);

    expect(ratesNow($second->id))->toBe(['ZWG' => '27.5']);
});

it('needs a rate for the whole business', function () {
    setRate(['currency' => 'ZWG', 'rate' => null])->assertSessionHasErrors('rate');
});

it('refuses a shop of another business or an archived one', function () {
    $other = createBusiness('Other', 'OTH1');
    $theirs = inBusiness($other, fn () => Store::query()->sole());
    $archived = inBusiness($this->business, function () {
        $store = Store::query()->create(['name' => 'Closed', 'code' => 'MBR3']);
        $store->forceFill(['archived_at' => now()])->save();

        return $store;
    });

    setRate(['currency' => 'ZWG', 'rate' => '27', 'store_id' => $theirs->id])->assertSessionHasErrors('store_id');
    setRate(['currency' => 'ZWG', 'rate' => '27', 'store_id' => $archived->id])->assertSessionHasErrors('store_id');
});

it('asks again before a rate that is far from the current one', function (string $rate) {
    setRate(['currency' => 'ZWG', 'rate' => '26.75']);

    setRate(['currency' => 'ZWG', 'rate' => $rate])->assertSessionHasErrors('confirmed');
    expect(ratesNow())->toBe(['ZWG' => '26.75']);

    setRate(['currency' => 'ZWG', 'rate' => $rate, 'confirmed' => true])->assertSessionHasNoErrors();
    expect(ratesNow())->toBe(['ZWG' => $rate]);
})->with(['267.5', '2.675', '33']);

it('does not ask for a change of up to a fifth', function () {
    setRate(['currency' => 'ZWG', 'rate' => '26.75']);

    setRate(['currency' => 'ZWG', 'rate' => '32.1'])->assertSessionHasNoErrors();
});

it('lets managers set rates, and anyone given the permission', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);

    $this->actingAs($manager);
    $this->get(route('business.exchange-rates.index'))->assertOk();
    setRate(['currency' => 'ZWG', 'rate' => '26.75'])->assertSessionHasNoErrors();
});

it('is refused to people without the permission', function () {
    $cashier = User::factory()->create();
    $membership = addMember($this->business, $cashier, SystemRole::Cashier);
    inBusiness($this->business, fn () => Role::query()->whereKey($membership->role_id)->update(['permissions' => ['sales.sell', 'backoffice.access']]));

    $this->actingAs($cashier);
    $this->get(route('business.exchange-rates.index'))->assertForbidden();
    setRate(['currency' => 'ZWG', 'rate' => '26.75'])->assertForbidden();
});

it('is for businesses whose plan sells', function () {
    setLicence($this->business, ['plan_id' => plan('stock_only')->id]);

    $this->get(route('business.exchange-rates.index'))->assertForbidden();
});

it('is read-only once the business is suspended', function () {
    setLicence($this->business, ['starts_on' => '2026-10-01', 'ends_on' => '2026-11-01', 'grace_days' => 7, 'is_trial' => false]);

    $this->from(route('business.exchange-rates.index'));
    setRate(['currency' => 'ZWG', 'rate' => '26.75'])->assertRedirect(route('business.exchange-rates.index'));

    expect(inBusiness($this->business, fn () => ExchangeRate::query()->count()))->toBe(0);
});

it('gives the till only the currencies with a rate', function () {
    expect(ratesNow())->toBe([]);

    setRate(['currency' => 'ZAR', 'rate' => '18.5']);

    expect(inBusiness($this->business, fn () => app(CurrentRates::class)->for(null)->base->getCurrencyCode()))->toBe('USD')
        ->and(ratesNow())->toBe(['ZAR' => '18.5']);
});
