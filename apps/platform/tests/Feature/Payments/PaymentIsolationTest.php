<?php

use App\Domain\Payments\Models\PaymentFeeRule;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\Models\PaymentMethodPrice;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| ADR 0003, ADR 0004, ADR 0019: payment methods, method prices and fee rules
| are tenant tables. Another business's rows cannot be read, changed or
| created, through Eloquent or raw SQL. Method prices and fee rules are
| append-only: a rule is never changed or deleted.
*/

beforeEach(function () {
    $owner = User::factory()->withTwoFactor()->create();
    $this->a = createBusiness('Shop A', 'HRE1');
    $this->b = createBusiness('Shop B', 'BYO1', $owner);
    $this->ecocash = inBusiness($this->b, fn () => PaymentMethod::query()->where('key', 'ecocash')->sole());

    $this->actingAs($owner);
    $this->post(route('business.payment-methods.prices.store', $this->ecocash), [
        'currency' => 'USD', 'type' => 'surcharge', 'percent' => '3', 'fixed' => '', 'effective_at' => null,
    ])->assertSessionHasNoErrors();
    $this->post(route('business.payment-methods.fees.store', $this->ecocash), [
        'currency' => 'USD', 'percent' => '1', 'fixed' => '', 'business_bears_imtt' => true, 'effective_at' => null,
    ])->assertSessionHasNoErrors();

    app(TenantContext::class)->forget();
    inBusiness($this->a);
});

it('hides another business\'s methods and rules', function (string $table) {
    expect(count(DB::select("select id from {$table} where business_id = ?", [$this->b->id])))->toBe(0);
})->with(['payment_methods', 'payment_method_prices', 'payment_fee_rules']);

it('shows only the current business\'s methods through Eloquent', function () {
    expect(PaymentMethod::query()->pluck('business_id')->unique()->all())->toBe([$this->a->id])
        ->and(PaymentMethodPrice::query()->count())->toBe(0)
        ->and(PaymentFeeRule::query()->count())->toBe(0);
});

it('refuses to write a method or rule for another business, even with raw SQL', function (string $sql) {
    DB::transaction(fn () => DB::insert($sql, [$this->b->id, $this->ecocash->id]));
})->with([
    "insert into payment_methods (id, business_id, name, enabled, currencies, needs_reference, position, created_at, updated_at) select gen_random_uuid(), ?, 'X' || ?::text, true, '[]', false, 9, now(), now()",
    "insert into payment_method_prices (id, business_id, payment_method_id, currency, type, percent, fixed_minor, effective_at, created_at) values (gen_random_uuid(), ?, ?, 'USD', 'surcharge', 1, 0, now(), now())",
    "insert into payment_fee_rules (id, business_id, payment_method_id, currency, percent, fixed_minor, business_bears_imtt, effective_at, created_at) values (gen_random_uuid(), ?, ?, 'USD', 1, 0, false, now(), now())",
])->throws(QueryException::class, 'row-level security');

it('never changes or deletes a method price or fee rule', function (string $table, string $model) {
    inBusiness($this->b, function () use ($table, $model) {
        $rule = $model::query()->sole();

        expect(fn () => $rule->forceFill(['percent' => '9'])->save())->toThrow(LogicException::class)
            ->and(fn () => DB::transaction(fn () => DB::update("update {$table} set percent = 9")))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete("delete from {$table}")))->toThrow(QueryException::class, 'append-only');
    });
})->with([
    ['payment_method_prices', PaymentMethodPrice::class],
    ['payment_fee_rules', PaymentFeeRule::class],
]);

it('keeps a built-in method without a name and a custom one with one', function () {
    inBusiness($this->a, fn () => DB::transaction(fn () => DB::insert(
        "insert into payment_methods (id, business_id, key, name, enabled, currencies, needs_reference, position, created_at, updated_at) values (gen_random_uuid(), ?, null, null, true, '[]', false, 9, now(), now())",
        [$this->a->id],
    )));
})->throws(QueryException::class, 'payment_methods_name');
