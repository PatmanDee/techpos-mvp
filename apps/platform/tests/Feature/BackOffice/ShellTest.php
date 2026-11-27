<?php

use App\Domain\Identity\Actions\SetPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The back-office shell: translations for React (ADR 0014), the current
| person's permissions for the navigation, and the dashboard's business
| summary and setup checklist (ONB-02 to ONB-07, DEV-01, 13.6).
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
});

it('shares the back-office translations with every page', function () {
    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('translations.backoffice.nav.dashboard', 'Dashboard')
            ->etc());
});

it('has an English translation for every key the React code uses', function () {
    $missing = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        if (! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
            continue;
        }

        // t('group.key') calls, and keys written as plain strings (breadcrumb titles).
        preg_match_all("/\\bt\\(\\s*'([a-z_]+\\.[A-Za-z0-9_.]+)'|'((?:backoffice|admin)\\.[A-Za-z0-9_.]+)'/", $file->getContents(), $matches);
        $keys = array_filter([...$matches[1], ...$matches[2]]);

        foreach ($keys as $key) {
            if (! Lang::has($key, 'en', false) || ! is_string(trans($key, [], 'en'))) {
                $missing[] = $file->getRelativePathname().': '.$key;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('shares the permissions the person holds in the current business', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.business.is_owner', true)
            ->where('auth.permissions', array_map(fn (Permission $p) => $p->value, Permission::cases())));

    $this->actingAs($manager)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.business.is_owner', false)
            ->where('auth.permissions', fn ($permissions) => in_array('employees.manage', $permissions->all(), true)
                && ! in_array('settings.manage', $permissions->all(), true)));
});

it('names the current business by its trading name when it has one', function () {
    inBusiness($this->business, fn () => $this->business->forceFill(['trading_name' => 'Mbare Mart'])->save());

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.business.name', 'Mbare Mart'));
});

it('shows the business summary on the dashboard', function () {
    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('business.name', 'Mbare Hardware')
            ->where('business.base_currency', 'USD')
            ->where('business.currencies', ['USD', 'ZWG', 'ZAR'])
            ->where('business.vat_registered', false)
            ->where('counts', ['shops' => 1, 'employees' => 1, 'devices' => 0]));
});

it('shows a setup checklist that follows what is done', function () {
    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist', [
            'details' => false,
            'shop' => true,
            'pins' => false,
            'device' => false,
            'two_factor' => true,
        ]));

    inBusiness($this->business, function () {
        $owner = Membership::query()->with('role')->sole();
        $this->business->forceFill(['address' => '12 Ardbennie Road, Mbare'])->save();
        app(SetPin::class)->handle($owner, $owner, '2580');
    });
    addDevice($this->business);

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist', [
            'details' => true,
            'shop' => true,
            'pins' => true,
            'device' => true,
            'two_factor' => true,
        ]));
});

it('counts PINs only for active staff, and needs every one of them', function () {
    $cashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);

    inBusiness($this->business, function () {
        $owner = Membership::query()->with('role')->where('user_id', $this->owner->id)->sole();
        app(SetPin::class)->handle($owner, $owner, '2580');
    });

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist.pins', false));

    inBusiness($this->business, fn () => $cashier->forceFill(['deactivated_at' => now()])->save());

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('checklist.pins', true)
            ->where('counts.employees', 1));
});

it('shows a manager without 2FA that it is still to do', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);

    $this->actingAs($manager)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist.two_factor', false));
});
