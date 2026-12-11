<?php

use App\Domain\Payments\ImttRates;
use App\Domain\Payments\Models\ImttRate;
use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PAY-12, spec 6.5, ADR 0019: IMTT is national, so ZimOrbit keeps one dated
| rate per currency for every business (2% on USD and 1.5% on ZiG since
| 1 January 2026), as it does VAT (ADR 0017). Operators schedule a change
| from a day that has not started. A business decides per method and
| currency whether it bears IMTT; the rate is never typed by the shop.
*/

function imttDay(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day, 'Africa/Harare');
}

it('seeds the IMTT rates, readable without a business', function () {
    app(TenantContext::class)->forget();
    $rates = app(ImttRates::class);

    expect((string) $rates->rateOn('USD', imttDay('2026-06-01')))->toBe('2')
        ->and((string) $rates->rateOn('ZWG', imttDay('2026-06-01')))->toBe('1.5')
        ->and($rates->rateOn('ZAR', imttDay('2026-06-01')))->toBeNull()
        ->and($rates->rateOn('USD', imttDay('2025-12-31')))->toBeNull();
});

it('never changes a rate row', function () {
    $rate = ImttRate::query()->firstOrFail();

    expect(fn () => $rate->forceFill(['rate_percent' => '3'])->save())->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => DB::update('update imtt_rates set rate_percent = 3')))->toThrow(QueryException::class, 'append-only');
});

describe('the console', function () {
    beforeEach(function () {
        $this->travelTo(new DateTimeImmutable('2026-12-01 09:00', new DateTimeZone('Africa/Harare')));
        $this->operator = operator();
        $this->operator->save();
        $this->actingAs($this->operator);
    });

    it('lists each currency\'s rates, marking the one in force', function () {
        ImttRate::query()->create(['currency' => 'USD', 'rate_percent' => '1.5', 'effective_from' => '2027-01-01']);

        $this->get(route('admin.imtt-rates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/imtt-rates/index')
                ->where('currencies', ['USD', 'ZWG', 'ZAR'])
                ->where('rates.USD.current', '2')
                ->where('rates.USD.history.0', ['rate' => '1.5', 'effective_from' => '2027-01-01', 'in_force' => false])
                ->where('rates.USD.history.1', ['rate' => '2', 'effective_from' => '2026-01-01', 'in_force' => true])
                ->where('rates.ZAR', ['current' => null, 'history' => []]));
    });

    it('schedules a new rate from a future day, and audits it', function () {
        $this->post(route('admin.imtt-rates.store'), ['currency' => 'ZWG', 'rate' => '1', 'effective_from' => '2027-01-01'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.imtt-rates.index'));

        expect((string) app(ImttRates::class)->rateOn('ZWG', imttDay('2027-01-01')))->toBe('1')
            ->and(PlatformAuditEntry::query()->where('action', 'imtt_rate.scheduled')->sole()->after)
            ->toEqual(['currency' => 'ZWG', 'rate' => '1', 'effective_from' => '2027-01-01']);
    });

    it('takes a rate of zero, if IMTT is ever abolished', function () {
        $this->post(route('admin.imtt-rates.store'), ['currency' => 'USD', 'rate' => '0', 'effective_from' => '2027-01-01'])
            ->assertSessionHasNoErrors();

        expect((string) app(ImttRates::class)->rateOn('USD', imttDay('2027-01-02')))->toBe('0');
    });

    it('refuses today or a past day, a day already taken, a bad rate or currency', function (array $input, string $field) {
        ImttRate::query()->create(['currency' => 'USD', 'rate_percent' => '1.5', 'effective_from' => '2027-01-01']);

        $this->post(route('admin.imtt-rates.store'), ['currency' => 'USD', 'rate' => '1', 'effective_from' => '2027-02-01', ...$input])
            ->assertSessionHasErrors($field);
    })->with([
        [['effective_from' => '2026-12-01'], 'effective_from'],
        [['effective_from' => '2027-01-01'], 'effective_from'],
        [['rate' => '101'], 'rate'],
        [['rate' => '1.23456'], 'rate'],
        [['currency' => 'EUR'], 'currency'],
    ]);

    it('is for operators only', function () {
        $this->actingAs(User::factory()->withTwoFactor()->create());

        $this->get(route('admin.imtt-rates.index'))->assertNotFound();
        $this->post(route('admin.imtt-rates.store'), ['currency' => 'USD', 'rate' => '1', 'effective_from' => '2027-01-01'])->assertNotFound();
    });
});
