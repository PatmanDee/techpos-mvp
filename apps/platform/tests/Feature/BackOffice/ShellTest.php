<?php

use App\Domain\Catalogue\Models\Product;
use App\Domain\Identity\Actions\SetPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Payments\Models\PaymentMethod;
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
            'staff' => false,
            'pins' => false,
            'products' => false,
            'device' => false,
            'two_factor' => true,
            'rates' => false,
            'payments' => false,
        ]));

    inBusiness($this->business, function () {
        $owner = Membership::query()->with('role')->sole();
        $this->business->forceFill(['address' => '12 Ardbennie Road, Mbare'])->save();
        app(SetPin::class)->handle($owner, $owner, '2580');
    });
    addDevice($this->business);
    inBusiness($this->business, fn () => Product::query()->create(['name' => 'Cement 50kg', 'tax_category' => 'standard', 'available_for_sale' => true]));
    foreach (['ZWG' => '26.75', 'ZAR' => '18.5'] as $currency => $rate) {
        $this->post(route('business.exchange-rates.store'), ['currency' => $currency, 'rate' => $rate, 'store_id' => null, 'effective_at' => null, 'confirmed' => false])
            ->assertSessionHasNoErrors();
    }
    $card = inBusiness($this->business, fn () => PaymentMethod::query()->where('key', 'card')->sole());
    $this->put(route('business.payment-methods.update', $card), ['enabled' => true, 'currencies' => ['USD'], 'needs_reference' => true])
        ->assertSessionHasNoErrors();

    $this->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist', [
            'details' => true,
            'shop' => true,
            'staff' => false,
            'pins' => true,
            'products' => true,
            'device' => true,
            'two_factor' => true,
            'rates' => true,
            'payments' => true,
        ]));
});

it('asks for exchange rates only when the business sells in more than one currency (CUR-02)', function () {
    $this->actingAs($this->owner);
    $this->post(route('business.exchange-rates.store'), ['currency' => 'ZWG', 'rate' => '26.75', 'store_id' => null, 'effective_at' => null, 'confirmed' => false]);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.rates', false));

    inBusiness($this->business, fn () => $this->business->currencies()->where('currency', 'ZAR')->update(['archived_at' => now()]));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.rates', true));

    inBusiness($this->business, fn () => $this->business->currencies()->where('currency', 'ZWG')->update(['archived_at' => now()]));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.rates', null));

    setLicence($this->business, ['plan_id' => plan('stock_only')->id]);
    inBusiness($this->business, fn () => $this->business->currencies()->update(['archived_at' => null]));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.rates', null));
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

it('counts staff as added once someone besides the first person is active (ONB-07, EMP-01)', function () {
    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist.staff', false));

    $cashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.staff', true));

    inBusiness($this->business, fn () => $cashier->forceFill(['deactivated_at' => now()])->save());

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.staff', false));
});

it('counts products as added only while one is not archived (PRD-01)', function () {
    $product = inBusiness($this->business, fn () => Product::query()->create(['name' => 'Cement 50kg', 'tax_category' => 'standard', 'available_for_sale' => true]));

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist.products', true));

    inBusiness($this->business, fn () => $product->forceFill(['archived_at' => now()])->save());

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.products', false));
});

it('leaves out the products step when the plan has neither selling nor stock (ADR 0017)', function () {
    $plan = plan('stock_only');
    $plan->forceFill(['modules' => ['core']])->save();
    setLicence($this->business, ['plan_id' => $plan->id]);

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('checklist.products', null));
});
