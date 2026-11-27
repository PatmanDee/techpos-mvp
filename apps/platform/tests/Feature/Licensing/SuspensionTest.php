<?php

use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0016: in grace the back office shows a banner counting the days left;
| once suspended it is read-only. Nothing is ever deleted, and a person can
| still sign out and look after their own account.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    setLicence($this->business, ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'grace_days' => 7, 'is_trial' => false]);
});

function onHarareDay(string $day): void
{
    test()->travelTo(new DateTimeImmutable("{$day} 10:00", new DateTimeZone('Africa/Harare')));
}

it('tells the back office how many grace days are left', function () {
    onHarareDay('2026-12-03');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.licence.status', 'grace')
            ->where('auth.licence.ends_on', '2026-11-30')
            ->where('auth.licence.grace_days_left', 4)
            ->where('auth.licence.read_only', false));
});

it('still lets the business make changes in grace', function () {
    onHarareDay('2026-12-03');
    setLicence($this->business, ['plan_id' => plan('business')->id]);

    $this->actingAs($this->owner)
        ->post(route('business.shops.store'), ['name' => 'Second', 'code' => 'MBR2'])
        ->assertSessionHasNoErrors();
});

it('makes the back office read-only once suspended', function () {
    onHarareDay('2026-12-08');

    $this->actingAs($this->owner)
        ->get(route('business.shops.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.licence.status', 'suspended')
            ->where('auth.licence.read_only', true));

    $this->from(route('business.shops.index'))
        ->post(route('business.shops.store'), ['name' => 'Second', 'code' => 'MBR2'])
        ->assertRedirect(route('business.shops.index'))
        ->assertInertiaFlash('toast.type', 'error');

    $this->put(route('business.details.update'), ['name' => 'Renamed', 'business_type' => 'hardware', 'vat_registered' => false])
        ->assertRedirect();

    expect(inBusiness($this->business, fn () => [Store::query()->count(), $this->business->fresh()->name]))
        ->toBe([1, 'Mbare Hardware']);
});

it('still lets a person change their own profile and sign out when suspended', function () {
    onHarareDay('2026-12-08');

    $this->actingAs($this->owner)
        ->patch(route('profile.update'), ['name' => 'New Name'])
        ->assertSessionHasNoErrors();

    expect($this->owner->fresh()->name)->toBe('New Name');

    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});

it('opens again for changes when the operator renews', function () {
    onHarareDay('2026-12-08');
    setLicence($this->business, ['ends_on' => '2027-01-31', 'plan_id' => plan('business')->id]);

    $this->actingAs($this->owner)
        ->post(route('business.shops.store'), ['name' => 'Second', 'code' => 'MBR2'])
        ->assertSessionHasNoErrors();
});
