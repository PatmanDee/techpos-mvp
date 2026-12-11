<?php

use App\Domain\Catalogue\Shared\Models\BarcodeSuggestion;
use App\Domain\Catalogue\Shared\SharedName;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0024: count badges in the sidebar, from real data, one cheap count
| each, sent with every page as `navCounts`: active employees without a
| till PIN, active tills not synced for a day (or, never synced, a day after
| registering), items below zero or running low (ADR 0027), and for
| operators the catalogue barcodes waiting for review.
| A count the person may not see is null, so no badge shows.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

it('counts employees without a PIN and tills not synced for a day', function () {
    addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    $gone = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    $withPin = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    inBusiness($this->business, function () use ($gone, $withPin) {
        Membership::query()->whereKey($gone->id)->update(['deactivated_at' => now()]);
        Membership::query()->whereKey($withPin->id)->update(['pin_hash' => 'hashed', 'pin_set_at' => now()]);
    });

    $stale = addDevice($this->business, 'POS1');
    $fresh = addDevice($this->business, 'POS2');
    addDevice($this->business, 'POS3');
    inBusiness($this->business, function () use ($stale, $fresh) {
        Device::query()->whereKey($stale->id)->update(['last_sync_at' => now()->subDays(2)]);
        Device::query()->whereKey($fresh->id)->update(['last_sync_at' => now()->subHour()]);
    });

    // The owner and one cashier have no PIN; POS3 was registered just now.
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navCounts', ['employees_without_pin' => 2, 'devices_not_synced' => 1, 'catalogue_suggestions' => null, 'stock_attention' => 0]));
});

it('sends null for what the person may not see', function () {
    // An accountant reads reports, so sees stock (ADR 0027).
    $accountant = User::factory()->create();
    addMember($this->business, $accountant, SystemRole::Accountant);

    $this->actingAs($accountant)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navCounts', ['employees_without_pin' => null, 'devices_not_synced' => null, 'catalogue_suggestions' => null, 'stock_attention' => 0]));
});

it('counts the catalogue barcodes waiting for an operator', function () {
    inBusiness($this->business, fn () => BarcodeSuggestion::query()->create([
        'barcode' => '6001234567892', 'name' => 'Cola', 'name_key' => SharedName::key('Cola'), 'category_name' => null,
    ]));
    $this->owner->forceFill(['is_platform_operator' => true])->save();

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navCounts.catalogue_suggestions', 1));
});
