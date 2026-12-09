<?php

use App\Domain\Currency\CurrentRates;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| CUR-02, ADR 0018, ADR 0025: a till picks the exchange rate in force from
| the dated rows it has synced, with ratesInForce in @pos/core. The server's
| CurrentRates must agree on every case in test-vectors/rates-in-force.json,
| so these rows are stored for real and read back through it.
*/

/**
 * @return array<string, array{0: array<string, mixed>}>
 */
function rateVectors(): array
{
    $cases = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/test-vectors/rates-in-force.json'), true, flags: JSON_THROW_ON_ERROR);

    $named = [];
    foreach ($cases as $case) {
        $named[$case['name']] = [$case];
    }

    return $named;
}

it('picks the rates in force as a till does', function (array $case) {
    $business = createBusiness('Mbare Hardware', 'MBR1');

    $rates = inBusiness($business, function () use ($business, $case) {
        $shops = [
            'shop-a' => Store::query()->sole()->id,
            'shop-b' => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1'])->id,
        ];

        // Accept exactly the vector's currencies besides the base.
        BusinessCurrency::query()->where('currency', '!=', $case['base'])->update(['archived_at' => now()]);
        foreach ($case['currencies'] as $position => $currency) {
            $existing = BusinessCurrency::query()->where('currency', $currency)->first();
            $existing !== null
                ? $existing->forceFill(['archived_at' => null])->save()
                : BusinessCurrency::query()->create(['currency' => $currency, 'is_transaction_currency' => false, 'smallest_cash_minor' => 100, 'position' => $position + 10]);
        }

        // In the order saved, so seq follows it.
        foreach ($case['rows'] as $row) {
            DB::table('exchange_rates')->insert([
                'id' => (string) Str::uuid7(),
                'business_id' => $business->id,
                'store_id' => $row['store'] === null ? null : $shops[$row['store']],
                'currency' => $row['currency'],
                'rate' => $row['rate'],
                'effective_at' => CarbonImmutable::parse($row['effective_at']),
                'created_at' => now(),
            ]);
        }

        return app(CurrentRates::class)->for(
            $case['store'] === null ? null : $shops[$case['store']],
            CarbonImmutable::parse($case['at']),
        );
    });

    expect(array_map(fn ($rate): string => (string) $rate, $rates->all()))->toBe($case['expected']);
})->with(rateVectors());
