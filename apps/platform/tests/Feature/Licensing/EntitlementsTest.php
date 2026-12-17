<?php

use App\Domain\Identity\SystemRole;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Limit;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

/*
| ADR 0016: one place answers "may this business use module X" (Pennant,
| scoped to the business) and "may it add one more shop, device or staff
| member". The limits hold in the actions, whatever calls them.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner, plan: 'shop');
    $this->entitlements = app(Entitlements::class);
});

describe('modules', function () {
    it('answers from the plan and the add-ons, through Pennant scoped to the business', function () {
        expect($this->entitlements->has($this->business->id, Module::Core))->toBeTrue()
            ->and($this->entitlements->has($this->business->id, Module::Selling))->toBeTrue()
            ->and($this->entitlements->has($this->business->id, Module::Fiscal))->toBeFalse()
            ->and(Feature::store('array')->for($this->business->id)->active(Module::Selling->feature()))->toBeTrue();

        setLicence($this->business, ['add_ons' => ['fiscal']]);

        expect($this->entitlements->has($this->business->id, Module::Fiscal))->toBeTrue()
            ->and($this->entitlements->modules($this->business->id))->toBe([Module::Core, Module::Selling, Module::Inventory, Module::Insights, Module::Payments, Module::Fiscal]);
    });

    it('keeps each business\'s modules apart', function () {
        $stockOnly = createBusiness('Stock Co', 'STK1', plan: 'stock_only');

        expect($this->entitlements->has($stockOnly->id, Module::Selling))->toBeFalse()
            ->and($this->entitlements->has($this->business->id, Module::Selling))->toBeTrue();
    });

    it('stores nothing in the features table: the licence is the only record', function () {
        $this->entitlements->has($this->business->id, Module::Selling);

        expect(DB::table('features')->count())->toBe(0);
    });

    it('shares the modules and the licence with the back office', function () {
        $this->actingAs($this->owner)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.modules', ['core', 'selling', 'inventory', 'insights', 'payments'])
                ->where('auth.licence.status', 'trial')
                ->where('auth.licence.plan', 'Shop'));
    });

    it('hides the till and stock permissions from the roles page when the business lacks the module', function () {
        $stockOwner = User::factory()->withTwoFactor()->create();
        createBusiness('Stock Co', 'STK1', $stockOwner, plan: 'stock_only');

        $this->actingAs($stockOwner)
            ->get(route('business.roles.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissionGroups', fn ($groups) => collect($groups)->pluck('key')->all() === ['stock', 'back_office']));
    });
});

describe('limits', function () {
    it('counts what is in use against the plan', function () {
        expect($this->entitlements->usage($this->business->id))->toBe([
            'shops' => ['used' => 1, 'max' => 1],
            'devices' => ['used' => 0, 'max' => 3],
            'staff' => ['used' => 1, 'max' => 10],
        ]);
    });

    it('refuses a shop beyond the plan\'s limit', function () {
        $this->actingAs($this->owner)
            ->post(route('business.shops.store'), ['name' => 'Second branch', 'code' => 'MBR2'])
            ->assertSessionHasErrors('limit');

        expect(inBusiness($this->business, fn () => Store::query()->count()))->toBe(1);
    });

    it('does not count archived shops', function () {
        setLicence($this->business, ['plan_id' => plan('business')->id]);
        $this->actingAs($this->owner)->post(route('business.shops.store'), ['name' => 'Second', 'code' => 'MBR2']);
        $this->post(route('business.shops.store'), ['name' => 'Third', 'code' => 'MBR3'])->assertSessionHasNoErrors();
        $this->post(route('business.shops.store'), ['name' => 'Fourth', 'code' => 'MBR4'])->assertSessionHasErrors('limit');

        $third = inBusiness($this->business, fn () => Store::query()->where('code', 'MBR3')->sole());
        $this->post(route('business.shops.archive', $third))->assertSessionHasNoErrors();

        $this->post(route('business.shops.store'), ['name' => 'Fourth', 'code' => 'MBR4'])->assertSessionHasNoErrors();
    });

    it('refuses a staff member beyond the limit, and frees a place on deactivation', function () {
        $plan = plan('shop');
        $plan->forceFill(['max_staff' => 2])->save();

        $cashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);

        $this->actingAs($this->owner)
            ->post(route('business.employees.store'), ['name' => 'Tariro', 'phone' => '', 'role_id' => $cashier->role_id])
            ->assertSessionHasErrors('limit');

        $this->post(route('business.employees.deactivate', $cashier))->assertSessionHasNoErrors();

        $this->post(route('business.employees.store'), ['name' => 'Tariro', 'phone' => '', 'role_id' => $cashier->role_id])
            ->assertSessionHasNoErrors();
    });

    it('applies an operator\'s change to a plan\'s limits at once', function () {
        expect($this->entitlements->canAdd($this->business->id, Limit::Shops))->toBeFalse();

        plan('shop')->forceFill(['max_shops' => 2])->save();

        expect($this->entitlements->canAdd($this->business->id, Limit::Shops))->toBeTrue();
    });

    it('allows any number when the plan has no limit', function () {
        plan('shop')->forceFill(['max_shops' => null])->save();

        expect($this->entitlements->canAdd($this->business->id, Limit::Shops))->toBeTrue()
            ->and($this->entitlements->usage($this->business->id)['shops']['max'])->toBeNull();
    });

    it('keeps everything after a downgrade, but adds nothing more', function () {
        setLicence($this->business, ['plan_id' => plan('business')->id]);
        $this->actingAs($this->owner)->post(route('business.shops.store'), ['name' => 'Second', 'code' => 'MBR2']);
        setLicence($this->business, ['plan_id' => plan('shop')->id]);

        expect(inBusiness($this->business, fn () => Store::query()->whereNull('archived_at')->count()))->toBe(2)
            ->and($this->entitlements->usage($this->business->id)['shops'])->toBe(['used' => 2, 'max' => 1]);

        $this->post(route('business.shops.store'), ['name' => 'Third', 'code' => 'MBR3'])->assertSessionHasErrors('limit');
    });
});

describe('a VAT-registered business that sells must have Fiscal', function () {
    it('refuses to turn VAT registration on without Fiscal', function () {
        $this->actingAs($this->owner)
            ->put(route('business.details.update'), [
                'name' => 'Mbare Hardware',
                'business_type' => 'hardware',
                'vat_registered' => true,
                'tin' => '1234567890',
                'vat_number' => '123456789',
            ])
            ->assertSessionHasErrors('vat_registered');

        expect(inBusiness($this->business, fn () => $this->business->fresh()->vat_registered))->toBeFalse();
    });

    it('allows it once Fiscal is added, or when the business does not sell', function (array $licence) {
        setLicence($this->business, $licence);

        $this->actingAs($this->owner)
            ->put(route('business.details.update'), [
                'name' => 'Mbare Hardware',
                'business_type' => 'hardware',
                'vat_registered' => true,
                'tin' => '1234567890',
                'vat_number' => '123456789',
            ])
            ->assertSessionHasNoErrors();
    })->with([
        'with the Fiscal add-on' => [['add_ons' => ['fiscal']]],
        'on the Stock only plan' => [fn () => ['plan_id' => plan('stock_only')->id]],
    ]);

    it('includes Fiscal in the trial of a VAT-registered business added through onboarding', function () {
        $business = app(CreateBusiness::class)->handle(User::factory()->create(), new NewBusiness(
            name: 'Taxed Ltd', businessType: BusinessType::General, storeName: 'Main', storeCode: 'TAX1',
            vatRegistered: true, tin: '1234567890', vatNumber: '123456789',
        ));
        app(TenantContext::class)->forget();

        expect(inBusiness($business, fn () => Licence::query()->sole()->add_ons))->toBe(['fiscal']);
    });
});
