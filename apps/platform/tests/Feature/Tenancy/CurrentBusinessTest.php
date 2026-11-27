<?php

use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0003, ADR 0011: the back office works in one business at a time. The
| choice lives in the session and is checked against the person's
| memberships on every request, then set as the tenant context.
*/

/**
 * Adds an existing person to a business with a system role.
 */
function addMember(Business $business, User $person, SystemRole $role): Membership
{
    $membership = inBusiness($business, function () use ($person, $role) {
        $owner = Membership::query()->with('role')->oldest()->firstOrFail();

        return app(AddEmployee::class)->handle($owner, $person->name, $person->phone, $role);
    });

    app(TenantContext::class)->forget();

    return $membership;
}

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
});

it('sends someone with no business to onboarding', function () {
    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertRedirect(route('onboarding.create'));
});

it('chooses the only business automatically and sets the tenant context', function () {
    $business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSessionHas('current_business_id', $business->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.business.id', $business->id)
            ->where('auth.business.name', 'Mbare Hardware')
            ->where('auth.business.role', 'Owner'));

    expect(app(TenantContext::class))
        ->businessId()->toBe($business->id)
        ->userId()->toBe($this->owner->id)
        ->and(Store::query()->sole()->code)->toBe('MBR1');
});

it('asks which business when there are several, and remembers the choice', function () {
    $first = createBusiness('First shop', 'ONE1', $this->owner);
    $second = createBusiness('Second shop', 'TWO1', $this->owner);
    createBusiness('Someone else\'s shop', 'OTH1');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertRedirect(route('businesses.index'));

    $this->get(route('businesses.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('businesses/index')
            ->has('businesses', 2)
            ->where('businesses.0.name', 'First shop')
            ->where('businesses.1.id', $second->id)
            ->where('currentBusinessId', null));

    $this->put(route('current-business.update'), ['business_id' => $second->id])
        ->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.business.name', 'Second shop'));

    $this->put(route('current-business.update'), ['business_id' => $first->id]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.business.name', 'First shop'));
});

it('refuses a business the person does not belong to', function (Closure $businessId) {
    createBusiness('First shop', 'ONE1', $this->owner);
    createBusiness('Second shop', 'TWO1', $this->owner);
    $this->other = createBusiness('Someone else\'s shop', 'OTH1');

    $this->actingAs($this->owner)
        ->put(route('current-business.update'), ['business_id' => $businessId()])
        ->assertSessionHasErrors('business_id')
        ->assertSessionMissing('current_business_id');
})->with([
    'another business' => [fn () => test()->other->id],
    'unknown id' => [fn () => '0193a5b0-0000-7000-8000-000000000000'],
    'not an id' => [fn () => 'everything'],
]);

it('ignores a tampered session and never sets another business as the context', function () {
    $other = createBusiness('Someone else\'s shop', 'OTH1');

    $this->actingAs($this->owner)
        ->withSession(['current_business_id' => $other->id])
        ->get(route('dashboard'))
        ->assertRedirect(route('onboarding.create'))
        ->assertSessionMissing('current_business_id');

    expect(app(TenantContext::class)->businessId())->toBeNull();
});

it('only offers businesses where the person may use the back office', function () {
    $business = createBusiness('Shop', 'HRE1');
    $manager = User::factory()->create();
    $cashier = User::factory()->create();
    addMember($business, $manager, SystemRole::Manager);
    addMember($business, $cashier, SystemRole::Cashier);

    $this->actingAs($manager)->get(route('dashboard'))->assertOk();

    app(TenantContext::class)->forget();

    $this->actingAs($cashier)
        ->get(route('dashboard'))
        ->assertRedirect(route('onboarding.create'));

    $this->put(route('current-business.update'), ['business_id' => $business->id])
        ->assertSessionHasErrors('business_id');
});

it('drops the business as soon as the membership is deactivated', function () {
    $business = createBusiness('Shop', 'HRE1');
    $manager = User::factory()->create();
    $membership = addMember($business, $manager, SystemRole::Manager);

    $this->actingAs($manager)->get(route('dashboard'))->assertOk();

    inBusiness($business, fn () => $membership->forceFill(['deactivated_at' => now()])->save());

    $this->get(route('dashboard'))
        ->assertRedirect(route('onboarding.create'))
        ->assertSessionMissing('current_business_id');
});

it('clears the tenant context for the next guest request', function () {
    createBusiness('Shop', 'HRE1', $this->owner);

    $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();
    $this->post(route('logout'));
    $this->get(route('home'))->assertOk();

    expect(app(TenantContext::class))
        ->businessId()->toBeNull()
        ->userId()->toBeNull();
});

it('keeps personal settings reachable without a business', function () {
    $this->actingAs($this->owner)->get(route('profile.edit'))->assertOk();
});
