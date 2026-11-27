<?php

use App\Domain\Devices\Actions\DeactivateDevice;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ONB-04, LOC-01: shops and their counters. Add, rename, archive. A shop's
| code is part of every receipt number (ADR 0010), so it is locked once a
| device has been registered to the shop (ADR 0014).
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->store = inBusiness($this->business, fn () => Store::query()->sole());
    $this->actingAs($this->owner);
});

it('lists the shops with their counters and devices', function () {
    addDevice($this->business);

    $this->get(route('business.shops.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/shops/index')
            ->has('shops', 1)
            ->where('shops.0.name', 'Main shop')
            ->where('shops.0.code', 'MBR1')
            ->where('shops.0.code_locked', true)
            ->where('shops.0.devices', 1)
            ->where('shops.0.archived', false)
            ->where('shops.0.counters.0.name', 'Till 1'));
});

it('adds a shop with a first counter', function () {
    $this->post(route('business.shops.store'), ['name' => 'Bulawayo', 'code' => 'byo1', 'address' => '5 Fife St'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.shops.index'));

    $shop = inBusiness($this->business, fn () => Store::query()->where('code', 'BYO1')->with('counters')->sole());

    expect($shop->name)->toBe('Bulawayo')
        ->and($shop->address)->toBe('5 Fife St')
        ->and($shop->counters->pluck('name')->all())->toBe(['Till 1'])
        ->and(audited($this->business, 'store.created')->after)->toEqual(['name' => 'Bulawayo', 'code' => 'BYO1', 'address' => '5 Fife St']);
});

it('refuses a shop code that is taken or malformed', function (string $code) {
    $this->post(route('business.shops.store'), ['name' => 'Second', 'code' => $code])
        ->assertSessionHasErrors('code');
})->with(['MBR1', 'mbr1', 'TOO-LONG-CODE', '']);

it('renames a shop and changes its code while no device uses it', function () {
    $this->put(route('business.shops.update', $this->store), ['name' => 'Mbare branch', 'code' => 'MBR2', 'address' => null])
        ->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => $this->store->fresh()))
        ->name->toBe('Mbare branch')
        ->code->toBe('MBR2')
        ->and(audited($this->business, 'store.updated'))
        ->before->toEqual(['name' => 'Main shop', 'code' => 'MBR1'])
        ->after->toEqual(['name' => 'Mbare branch', 'code' => 'MBR2']);
});

it('locks the shop code once a device has been registered there, even after deactivation', function () {
    $device = addDevice($this->business);
    inBusiness($this->business, fn () => app(DeactivateDevice::class)->handle(
        Membership::query()->with('role')->sole(),
        $device,
    ));

    $this->put(route('business.shops.update', $this->store), ['name' => 'Renamed', 'code' => 'NEW1'])
        ->assertSessionHasErrors('code');

    $this->put(route('business.shops.update', $this->store), ['name' => 'Renamed', 'code' => 'MBR1'])
        ->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => $this->store->fresh()))
        ->name->toBe('Renamed')
        ->code->toBe('MBR1');
});

it('archives a shop that has no active devices', function () {
    $this->post(route('business.shops.store'), ['name' => 'Bulawayo', 'code' => 'BYO1']);
    $second = inBusiness($this->business, fn () => Store::query()->where('code', 'BYO1')->sole());

    $this->post(route('business.shops.archive', $second))->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => $second->fresh()->archived_at))->not->toBeNull()
        ->and(audited($this->business, 'store.archived')->subject_id)->toBe($second->id);
});

it('keeps the last shop, and shops with active devices', function () {
    $this->post(route('business.shops.archive', $this->store))->assertSessionHasErrors('shop');

    $this->post(route('business.shops.store'), ['name' => 'Bulawayo', 'code' => 'BYO1']);
    addDevice($this->business);

    $this->post(route('business.shops.archive', $this->store))->assertSessionHasErrors('shop');

    expect(inBusiness($this->business, fn () => $this->store->fresh()->archived_at))->toBeNull();
});

it('adds, renames and archives counters', function () {
    $this->post(route('business.counters.store', $this->store), ['name' => 'Till 2'])->assertSessionHasNoErrors();
    $counter = inBusiness($this->business, fn () => Counter::query()->where('name', 'Till 2')->sole());

    $this->put(route('business.counters.update', $counter), ['name' => 'Back till'])->assertSessionHasNoErrors();
    $this->post(route('business.counters.archive', $counter))->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => $counter->fresh()))
        ->name->toBe('Back till')
        ->archived_at->not->toBeNull();

    foreach (['counter.created', 'counter.updated', 'counter.archived'] as $action) {
        expect(audited($this->business, $action)->subject_id)->toBe($counter->id);
    }
});

it('keeps a counter that an active device uses', function () {
    $counter = inBusiness($this->business, fn () => Counter::query()->sole());
    $device = addDevice($this->business);
    inBusiness($this->business, fn () => $device->forceFill(['counter_id' => $counter->id])->save());

    $this->post(route('business.counters.archive', $counter))->assertSessionHasErrors('counter');
});

it('is only for people who manage settings', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);
    $this->actingAs($manager);

    $this->get(route('business.shops.index'))->assertForbidden();
    $this->post(route('business.shops.store'), ['name' => 'X', 'code' => 'X1'])->assertForbidden();
    $this->put(route('business.shops.update', $this->store), ['name' => 'X', 'code' => 'MBR1'])->assertForbidden();
    $this->post(route('business.shops.archive', $this->store))->assertForbidden();
});

it('cannot reach another business\'s shops or counters', function () {
    $other = createBusiness('Other', 'OTH1');
    [$theirStore, $theirCounter] = inBusiness($other, fn () => [Store::query()->sole(), Counter::query()->sole()]);

    $this->put(route('business.shops.update', $theirStore), ['name' => 'Mine now', 'code' => 'OTH1'])->assertNotFound();
    $this->post(route('business.shops.archive', $theirStore))->assertNotFound();
    $this->post(route('business.counters.store', $theirStore), ['name' => 'Sneaky'])->assertNotFound();
    $this->put(route('business.counters.update', $theirCounter), ['name' => 'Mine now'])->assertNotFound();

    expect(inBusiness($other, fn () => $theirStore->fresh()->name))->toBe('Main shop');
});
