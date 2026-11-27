<?php

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| DEV-02, DEV-03: the registered devices, and remote deactivation from the
| back office (until now only possible from a device, with a PIN). It uses
| the same DeactivateDevice action: tokens revoked at once, audited.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

it('lists the devices with their shop, status and last sync', function () {
    $device = addDevice($this->business, 'POS1');
    inBusiness($this->business, fn () => $device->forceFill([
        'counter_id' => Counter::query()->sole()->id,
        'last_sync_at' => '2026-11-27 08:30:00',
    ])->save());

    $this->get(route('business.devices.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/devices/index')
            ->has('devices', 1)
            ->where('devices.0.id', $device->id)
            ->where('devices.0.name', 'Till phone POS1')
            ->where('devices.0.receipt_prefix', 'MBR1-POS1')
            ->where('devices.0.shop', 'Main shop')
            ->where('devices.0.counter', 'Till 1')
            ->where('devices.0.platform', 'android')
            ->where('devices.0.app_version', '1.0.0')
            ->where('devices.0.active', true)
            ->where('devices.0.last_sync_at', '2026-11-27T08:30:00+00:00')
            ->where('devices.0.registered_by', 'Tendai Moyo'));
});

it('deactivates a device and revokes its tokens', function () {
    $device = addDevice($this->business);
    inBusiness($this->business, fn () => $device->createToken('pos-device', ['device']));

    $this->post(route('business.devices.deactivate', $device))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.devices.index'));

    expect(inBusiness($this->business, fn () => $device->fresh()))
        ->status->toBe(Device::DEACTIVATED)
        ->deactivated_by_user_id->toBe($this->owner->id)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $device->id)->count())->toBe(0)
        ->and(audited($this->business, 'device.deactivated')->actor_user_id)->toBe($this->owner->id);

    // Again: nothing changes and nothing more is audited.
    $this->post(route('business.devices.deactivate', $device))->assertSessionHasNoErrors();
    audited($this->business, 'device.deactivated');
});

it('lets managers manage devices but not accountants', function () {
    $device = addDevice($this->business);
    $manager = User::factory()->create();
    $accountant = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);
    addMember($this->business, $accountant, SystemRole::Accountant);

    $this->actingAs($accountant)->get(route('business.devices.index'))->assertForbidden();
    $this->actingAs($accountant)->post(route('business.devices.deactivate', $device))->assertForbidden();

    $this->actingAs($manager)->post(route('business.devices.deactivate', $device))->assertSessionHasNoErrors();
});

it('cannot reach another business\'s devices', function () {
    $other = createBusiness('Other', 'OTH1');
    $theirs = addDevice($other);

    $this->post(route('business.devices.deactivate', $theirs))->assertNotFound();

    expect(inBusiness($other, fn () => $theirs->fresh()->status))->toBe(Device::ACTIVE);
});

it('does not offer archived shops or counters for registering a device', function () {
    $store = inBusiness($this->business, fn () => Store::query()->sole());
    $this->post(route('business.counters.store', $store), ['name' => 'Old till']);
    $old = inBusiness($this->business, fn () => Counter::query()->where('name', 'Old till')->sole());
    $this->post(route('business.counters.archive', $old))->assertSessionHasNoErrors();

    $this->postJson('/api/v1/devices/register/options', ['phone' => $this->owner->phone, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('businesses.0.stores.0.counters', fn (array $counters) => collect($counters)->pluck('name')->all() === ['Till 1']);
});
