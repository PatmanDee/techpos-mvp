<?php

use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| TAX-02, TAX-03, TAX-06, ADR 0017: VAT rates are national. ZimOrbit keeps one
| dated table for every business (standard 15.5% from 1 January 2026,
| zero-rated and exempt at 0); operators schedule a change ahead of the day
| it takes effect. A rate is never edited: a change is a new dated row.
*/

function harareDay(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day, 'Africa/Harare');
}

it('seeds the ZIMRA rates, readable without a business', function () {
    app(TenantContext::class)->forget();
    $rates = app(TaxRates::class);

    expect((string) $rates->rateOn(TaxCategory::Standard, harareDay('2026-06-01')))->toBe('15.5000')
        ->and((string) $rates->rateOn(TaxCategory::ZeroRated, harareDay('2026-06-01')))->toBe('0.0000')
        ->and((string) $rates->rateOn(TaxCategory::Exempt, harareDay('2026-06-01')))->toBe('0.0000');
});

it('uses the rate in force on the day, so a future change is scheduled in advance', function () {
    TaxRate::query()->create(['category' => TaxCategory::Standard, 'rate_percent' => '16', 'effective_from' => '2027-07-01']);
    $rates = app(TaxRates::class);

    expect((string) $rates->rateOn(TaxCategory::Standard, harareDay('2027-06-30')))->toBe('15.5000')
        ->and((string) $rates->rateOn(TaxCategory::Standard, harareDay('2027-07-01')))->toBe('16.0000');
});

it('never changes a rate row', function () {
    $rate = TaxRate::query()->firstOrFail();

    expect(fn () => $rate->forceFill(['rate_percent' => '20'])->save())->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => DB::update('update tax_rates set rate_percent = 20')))->toThrow(QueryException::class, 'append-only');
});

describe('the console', function () {
    beforeEach(function () {
        $this->travelTo(new DateTimeImmutable('2026-12-01 09:00', new DateTimeZone('Africa/Harare')));
        $this->operator = operator();
        $this->operator->save();
        $this->actingAs($this->operator);
    });

    it('lists each category\'s rates, marking the one in force', function () {
        TaxRate::query()->create(['category' => TaxCategory::Standard, 'rate_percent' => '16', 'effective_from' => '2027-07-01']);

        $this->get(route('admin.tax-rates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/tax-rates/index')
                ->where('categories.0.key', 'standard')
                ->where('categories.0.current', '15.5')
                ->where('categories.0.rates.0', ['rate' => '16', 'effective_from' => '2027-07-01', 'in_force' => false])
                ->where('categories.0.rates.1', ['rate' => '15.5', 'effective_from' => '2026-01-01', 'in_force' => true]));
    });

    it('schedules a new rate from a future day, and audits it', function () {
        $this->post(route('admin.tax-rates.store'), ['category' => 'standard', 'rate' => '16', 'effective_from' => '2027-01-01'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.tax-rates.index'));

        expect(TaxRate::query()->where('effective_from', '2027-01-01')->sole()->rate_percent)->toBe('16.0000')
            ->and(PlatformAuditEntry::query()->where('action', 'tax_rate.scheduled')->sole()->after)
            ->toEqual(['category' => 'standard', 'rate' => '16', 'effective_from' => '2027-01-01']);
    });

    it('checks the new rate', function (array $form, string $field) {
        $this->post(route('admin.tax-rates.store'), [...['category' => 'standard', 'rate' => '16', 'effective_from' => '2027-01-01'], ...$form])
            ->assertSessionHasErrors($field);
    })->with([
        'a day already past' => [['effective_from' => '2026-11-30'], 'effective_from'],
        'the same day twice' => [['effective_from' => '2026-01-01'], 'effective_from'],
        'a negative rate' => [['rate' => '-1'], 'rate'],
        'five decimals' => [['rate' => '15.12345'], 'rate'],
        'unknown category' => [['category' => 'luxury'], 'category'],
    ]);

    it('is for operators only', function () {
        $owner = User::factory()->withTwoFactor()->create();
        createBusiness('Shop', 'HRE1', $owner);

        $this->actingAs($owner)->get(route('admin.tax-rates.index'))->assertNotFound();
    });
});
