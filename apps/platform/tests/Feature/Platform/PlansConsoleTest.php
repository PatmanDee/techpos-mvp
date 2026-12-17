<?php

use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Models\ModuleDefinition;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0016: operators manage the plans (modules, limits, USD price per shop
| per month) and the add-on prices. Prices go in as decimal strings and are
| stored as integer minor units; never a float.
*/

beforeEach(function () {
    $this->operator = operator();
    $this->operator->save();
    $this->actingAs($this->operator);
});

function planForm(array $overrides = []): array
{
    return array_merge([
        'name' => 'Shop',
        'price' => '12.50',
        'modules' => ['selling', 'inventory'],
        'max_shops' => '2',
        'max_devices' => '4',
        'max_staff' => '',
    ], $overrides);
}

it('lists the plans and add-ons with their prices', function () {
    createBusiness('On Shop', 'SHP1', plan: 'shop');

    $this->get(route('admin.plans.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/plans/index')
            ->has('plans', 4)
            ->where('plans.2.key', 'shop')
            ->where('plans.2.name', 'Shop')
            ->where('plans.2.price', '10.00')
            ->where('plans.2.modules', ['core', 'selling', 'inventory', 'insights', 'payments'])
            ->where('plans.2.max_shops', 1)
            ->where('plans.2.clients', 1)
            ->where('addOns.0', ['key' => 'fiscal', 'price' => '10.00', 'price_unit' => 'device'])
            ->where('modules', fn ($modules) => collect($modules)->pluck('key')->all() === ['selling', 'inventory', 'insights', 'payments']));
});

it('changes a plan\'s name, price, modules and limits, and audits it', function () {
    $plan = plan('shop');

    $this->put(route('admin.plans.update', $plan), planForm())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.plans.index'));

    expect($plan->fresh())
        ->price_minor->toBe(1250)
        ->max_shops->toBe(2)
        ->max_devices->toBe(4)
        ->max_staff->toBeNull()
        ->and($plan->fresh()->modules())->toHaveCount(3);

    $entry = PlatformAuditEntry::query()->where('action', 'plan.updated')->sole();
    expect($entry->after)->toMatchArray(['price_minor' => 1250, 'max_shops' => 2, 'max_devices' => 4, 'max_staff' => null]);
});

it('keeps a business\'s licence price when its plan\'s price changes', function () {
    $business = createBusiness('On Shop', 'SHP1', plan: 'shop');

    $this->put(route('admin.plans.update', plan('shop')), planForm(['price' => '15.00']));

    expect(inBusiness($business, fn () => Licence::current()?->plan_price_minor))->toBe(1000);
});

it('checks the plan', function (array $form, string $field) {
    $this->put(route('admin.plans.update', plan('shop')), planForm($form))->assertSessionHasErrors($field);
})->with([
    'price with three decimals' => [['price' => '12.345'], 'price'],
    'negative price' => [['price' => '-1'], 'price'],
    'price not a number' => [['price' => 'ten'], 'price'],
    'an add-on in a plan' => [['modules' => ['selling', 'fiscal']], 'modules.1'],
    'no shop allowed' => [['max_shops' => '0'], 'max_shops'],
    'no name' => [['name' => ''], 'name'],
]);

it('adds a plan with a key made from its name', function () {
    $this->post(route('admin.plans.store'), planForm(['name' => 'Market stall', 'price' => '3', 'modules' => ['selling']]))
        ->assertSessionHasNoErrors();

    $plan = Plan::query()->where('key', 'market_stall')->sole();
    expect($plan->price_minor)->toBe(300)
        ->and($plan->position)->toBe(4)
        ->and(PlatformAuditEntry::query()->where('action', 'plan.created')->count())->toBe(1);
});

it('archives a plan: clients on it keep it, new clients cannot get it', function () {
    $business = createBusiness('On Free', 'FRE1', plan: 'free');

    $this->post(route('admin.plans.archive', plan('free')))->assertSessionHasNoErrors();

    expect(plan('free')->archived_at)->not->toBeNull();

    $this->get(route('admin.clients.create'))
        ->assertInertia(fn (Assert $page) => $page->where('plans', fn ($plans) => ! collect($plans)->pluck('key')->contains('free')));

    $this->put(route('admin.clients.plan', $business), ['plan_id' => plan('free')->id])->assertSessionHasErrors('plan_id');
});

it('sets an add-on\'s price', function () {
    $this->put(route('admin.add-ons.update', 'fiscal'), ['price' => '8.00'])->assertSessionHasNoErrors();

    expect(ModuleDefinition::query()->findOrFail('fiscal')->price_minor)->toBe(800)
        ->and(PlatformAuditEntry::query()->where('action', 'add_on.price_changed')->sole()->after)->toBe(['module' => 'fiscal', 'price_minor' => 800]);

    $this->put(route('admin.add-ons.update', 'selling'), ['price' => '8.00'])->assertNotFound();
});

it('is for operators only', function () {
    $owner = User::factory()->withTwoFactor()->create();
    createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)->get(route('admin.plans.index'))->assertNotFound();
    $this->put(route('admin.plans.update', plan('shop')), planForm(['price' => '0']))->assertNotFound();

    expect(plan('shop')->price_minor)->toBe(1000);
});
