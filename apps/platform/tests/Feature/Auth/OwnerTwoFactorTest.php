<?php

use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;

/*
| ADR 0005, ADR 0011, spec 13.6: two-factor authentication is mandatory for
| owners. An owner without it is sent to the security settings and can do
| nothing else in the back office until it is on.
*/

it('sends an owner without two-factor authentication to the security settings', function () {
    $owner = User::factory()->create();
    createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertRedirect(route('security.edit'));
});

it('does not count two-factor authentication that was never confirmed', function () {
    $owner = User::factory()->create(['two_factor_secret' => encrypt('secret')]);
    createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertRedirect(route('security.edit'));
});

it('lets an owner with two-factor authentication in', function () {
    $owner = User::factory()->withTwoFactor()->create();
    createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)->get(route('dashboard'))->assertOk();
});

it('still lets the owner reach the pages needed to turn it on', function () {
    $owner = User::factory()->create();
    createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk();

    $this->get(route('profile.edit'))->assertOk();
    $this->get(route('businesses.index'))->assertOk();
});

it('does not require it of managers', function () {
    $business = createBusiness('Shop', 'HRE1');
    $manager = User::factory()->create();

    inBusiness($business, fn () => app(AddEmployee::class)->handle(
        Membership::query()->with('role')->sole(),
        $manager->name,
        $manager->phone,
        SystemRole::Manager,
    ));
    app(TenantContext::class)->forget();

    $this->actingAs($manager)->get(route('dashboard'))->assertOk();
});

it('applies in whichever business the person is an owner', function () {
    $person = User::factory()->create();
    $managed = createBusiness('Managed shop', 'MAN1');
    $owned = createBusiness('Own shop', 'OWN1', $person);

    inBusiness($managed, fn () => app(AddEmployee::class)->handle(
        Membership::query()->with('role')->sole(),
        $person->name,
        $person->phone,
        SystemRole::Manager,
    ));
    app(TenantContext::class)->forget();

    $this->actingAs($person)
        ->withSession(['current_business_id' => $managed->id])
        ->get(route('dashboard'))
        ->assertOk();

    $this->put(route('current-business.update'), ['business_id' => $owned->id]);

    $this->get(route('dashboard'))->assertRedirect(route('security.edit'));
});
