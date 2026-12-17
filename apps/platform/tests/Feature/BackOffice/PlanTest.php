<?php

use App\Domain\Identity\SystemRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0016: the owner sees the business's plan, modules, limits used,
| licence dates and status, read-only. Only ZimOrbit changes them.
*/

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-01 09:00', new DateTimeZone('Africa/Harare')));
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner, plan: 'shop');
    setLicence($this->business, ['add_ons' => ['fiscal'], 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
});

it('shows the owner the plan, modules, limits used, dates and status', function () {
    addDevice($this->business);

    $this->actingAs($this->owner)
        ->get(route('business.plan'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/plan')
            ->where('plan.name', 'Shop')
            ->where('plan.price', '10.00')
            ->where('modules', [
                ['key' => 'core', 'included' => true],
                ['key' => 'selling', 'included' => true],
                ['key' => 'inventory', 'included' => true],
                ['key' => 'insights', 'included' => true],
                ['key' => 'payments', 'included' => true],
                ['key' => 'fiscal', 'included' => true],
                ['key' => 'messaging', 'included' => false],
            ])
            ->where('usage', [
                'shops' => ['used' => 1, 'max' => 1],
                'devices' => ['used' => 1, 'max' => 3],
                'staff' => ['used' => 1, 'max' => 10],
            ])
            ->where('licence.starts_on', '2026-12-01')
            ->where('licence.ends_on', '2026-12-31')
            ->where('licence.grace_days', 7)
            ->where('licence.status', 'trial')
            ->where('licence.days_left', 30));
});

it('is for the owner only', function () {
    $manager = User::factory()->withTwoFactor()->create();
    addMember($this->business, $manager, SystemRole::Manager);

    $this->actingAs($manager)->get(route('business.plan'))->assertForbidden();
});

it('still opens when the business is suspended', function () {
    setLicence($this->business, ['suspended_at' => now()]);

    $this->actingAs($this->owner)
        ->get(route('business.plan'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('licence.status', 'suspended'));
});
