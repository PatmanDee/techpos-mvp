<?php

use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| ADR 0003, ADR 0004, ADR 0018: exchange rates are a tenant table. Another
| business's rates cannot be read, changed or created, through Eloquent or
| raw SQL, and no rate is ever changed or deleted.
*/

beforeEach(function () {
    $owner = User::factory()->withTwoFactor()->create();
    $this->a = createBusiness('Shop A', 'HRE1');
    $this->b = createBusiness('Shop B', 'BYO1', $owner);

    $this->actingAs($owner)->post(route('business.exchange-rates.store'), [
        'currency' => 'ZWG', 'rate' => '26.75', 'store_id' => null, 'effective_at' => null, 'confirmed' => false,
    ])->assertSessionHasNoErrors();

    app(TenantContext::class)->forget();
    inBusiness($this->a);
});

it('hides another business\'s rates', function () {
    expect(ExchangeRate::query()->count())->toBe(0)
        ->and(count(DB::select('select id from exchange_rates where business_id = ?', [$this->b->id])))->toBe(0);
});

it('refuses to write a rate for another business, even with raw SQL', function () {
    DB::transaction(fn () => DB::insert(
        "insert into exchange_rates (id, business_id, currency, rate, effective_at, created_at) values (gen_random_uuid(), ?, 'ZWG', 1, now(), now())",
        [$this->b->id],
    ));
})->throws(QueryException::class, 'row-level security');

it('never changes or deletes a rate', function () {
    inBusiness($this->b, function () {
        $rate = ExchangeRate::query()->sole();

        expect(fn () => $rate->forceFill(['rate' => '1'])->save())->toThrow(LogicException::class)
            ->and(fn () => DB::transaction(fn () => DB::update('update exchange_rates set rate = 1')))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete('delete from exchange_rates')))->toThrow(QueryException::class, 'append-only');
    });
});

it('refuses a business-wide row without a rate', function () {
    inBusiness($this->b, fn () => DB::transaction(fn () => DB::insert(
        "insert into exchange_rates (id, business_id, currency, rate, effective_at, created_at) values (gen_random_uuid(), ?, 'ZAR', null, now(), now())",
        [$this->b->id],
    )));
})->throws(QueryException::class, 'exchange_rates_rate');
