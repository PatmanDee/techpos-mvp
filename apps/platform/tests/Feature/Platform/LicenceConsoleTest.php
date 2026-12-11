<?php

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0016: operators run each client's licence from the console: the plan,
| add-ons, dates and grace days when adding a client, then changing the
| plan, add-ons, renewing, suspending and reactivating. Each change is a
| new licence version and an entry in the operators' audit log.
*/

beforeEach(function () {
    $this->operator = operator();
    $this->operator->save();
    $this->travelTo(new DateTimeImmutable('2026-12-01 09:00', new DateTimeZone('Africa/Harare')));
});

function addClient(array $overrides = []): Business
{
    $response = test()->actingAs(test()->operator)
        ->post(route('admin.clients.store'), newClient($overrides))
        ->assertSessionHasNoErrors();

    app(TenantContext::class)->forget();
    app(TenantContext::class)->setPlatformOperator(true);
    $business = Business::query()->findOrFail(basename((string) $response->headers->get('Location')));
    app(TenantContext::class)->forget();

    return $business;
}

function currentLicence(Business $business): Licence
{
    return inBusiness($business, fn () => Licence::current());
}

describe('adding a client', function () {
    it('offers the plans and fills in the default licence', function () {
        $this->actingAs($this->operator)
            ->get(route('admin.clients.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clients/create')
                ->where('plans', fn ($plans) => collect($plans)->pluck('key')->all() === ['free', 'stock_only', 'shop', 'business'])
                ->where('addOns', fn ($addOns) => collect($addOns)->pluck('key')->all() === ['fiscal', 'messaging'])
                ->where('defaults', [
                    'plan_id' => plan('shop')->id,
                    'starts_on' => '2026-12-01',
                    'ends_on' => '2026-12-31',
                    'grace_days' => 7,
                    'is_trial' => true,
                ]));
    });

    it('starts the licence the operator chose', function () {
        $business = addClient([
            'plan_id' => plan('business')->id,
            'add_ons' => ['messaging'],
            'starts_on' => '2026-12-01',
            'ends_on' => '2027-11-30',
            'grace_days' => 14,
            'is_trial' => false,
        ]);

        expect(currentLicence($business))
            ->plan_id->toBe(plan('business')->id)
            ->add_ons->toBe(['messaging'])
            ->ends_on->toDateString()->toBe('2027-11-30')
            ->grace_days->toBe(14)
            ->is_trial->toBeFalse()
            ->plan_price_minor->toBe(2500)
            ->created_by_user_id->toBe($this->operator->id);

        expect(PlatformAuditEntry::query()->where('action', 'licence.started')->sole())
            ->operator_user_id->toBe($this->operator->id)
            ->business_id->toBe($business->id)
            ->after->toMatchArray(['plan' => 'business', 'ends_on' => '2027-11-30', 'grace_days' => 14]);
    });

    it('uses the default trial when no licence is given', function () {
        $licence = currentLicence(addClient());

        expect($licence)
            ->plan_id->toBe(plan('shop')->id)
            ->ends_on->toDateString()->toBe('2026-12-31')
            ->is_trial->toBeTrue();
    });

    it('checks the licence', function (array $licence, string $field) {
        $this->actingAs($this->operator)
            ->post(route('admin.clients.store'), newClient($licence))
            ->assertSessionHasErrors($field);
    })->with([
        'ends before it starts' => [['starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'], 'ends_on'],
        'too much grace' => [['grace_days' => 91], 'grace_days'],
        'unknown plan' => [['plan_id' => '019b0000-0000-7000-8000-000000000000'], 'plan_id'],
        'not an add-on' => [['add_ons' => ['selling']], 'add_ons.0'],
    ]);
});

describe('a client\'s licence', function () {
    beforeEach(function () {
        $this->business = addClient();
        $this->actingAs($this->operator);
    });

    it('changes the plan as a new version, keeping the old one', function () {
        $this->put(route('admin.clients.plan', $this->business), ['plan_id' => plan('business')->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.clients.show', $this->business));

        $versions = inBusiness($this->business, fn () => Licence::query()->orderBy('version')->get());

        expect($versions)->toHaveCount(2)
            ->and($versions[0]->plan_id)->toBe(plan('shop')->id)
            ->and($versions[1]->plan_id)->toBe(plan('business')->id)
            ->and($versions[1]->change_type->value)->toBe('plan_changed')
            ->and($versions[1]->ends_on->toDateString())->toBe('2026-12-31')
            ->and(PlatformAuditEntry::query()->where('action', 'licence.plan_changed')->count())->toBe(1);
    });

    it('adds and removes add-ons, copying their prices', function () {
        $this->put(route('admin.clients.add-ons', $this->business), ['add_ons' => ['fiscal', 'messaging']])
            ->assertSessionHasNoErrors();

        expect(currentLicence($this->business))
            ->add_ons->toBe(['fiscal', 'messaging'])
            ->add_on_prices->toBe(['fiscal' => 1000, 'messaging' => 0]);

        $this->put(route('admin.clients.add-ons', $this->business), ['add_ons' => []])->assertSessionHasNoErrors();

        expect(currentLicence($this->business)->add_ons)->toBe([]);
    });

    it('refuses a licence without Fiscal for a VAT-registered business that sells', function () {
        $this->put(route('admin.clients.add-ons', $this->business), ['add_ons' => ['fiscal']]);
        inBusiness($this->business, fn () => $this->business->forceFill(['vat_registered' => true, 'tin' => '1234567890', 'vat_number' => '123456789'])->save());
        app(TenantContext::class)->forget();

        $this->put(route('admin.clients.add-ons', $this->business), ['add_ons' => []])
            ->assertSessionHasErrors('add_ons');

        // Stock only does not sell, so it needs no Fiscal.
        $this->put(route('admin.clients.add-ons', $this->business), ['add_ons' => []]);
        $this->put(route('admin.clients.plan', $this->business), ['plan_id' => plan('stock_only')->id])
            ->assertSessionHasNoErrors();
    });

    it('renews: a new end date, the trial over, active again', function () {
        $this->post(route('admin.clients.renew', $this->business), ['ends_on' => '2027-12-31', 'grace_days' => 10, 'note' => 'Paid a year by EcoCash'])
            ->assertSessionHasNoErrors();

        expect(currentLicence($this->business))
            ->ends_on->toDateString()->toBe('2027-12-31')
            ->grace_days->toBe(10)
            ->is_trial->toBeFalse()
            ->note->toBe('Paid a year by EcoCash');

        $this->get(route('admin.clients.show', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('client.licence.status', 'active'));
    });

    it('refuses a renewal that ends in the past', function () {
        $this->post(route('admin.clients.renew', $this->business), ['ends_on' => '2026-11-30', 'grace_days' => 7])
            ->assertSessionHasErrors('ends_on');
    });

    it('suspends now and reactivates', function () {
        $this->post(route('admin.clients.suspend', $this->business), ['note' => 'Asked to pause'])->assertSessionHasNoErrors();

        $this->get(route('admin.clients.show', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('client.licence.status', 'suspended'));

        $this->post(route('admin.clients.reactivate', $this->business))->assertSessionHasNoErrors();

        $this->get(route('admin.clients.show', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('client.licence.status', 'trial'));

        expect(PlatformAuditEntry::query()->whereIn('action', ['licence.suspended', 'licence.reactivated'])->count())->toBe(2);
    });

    it('asks for a renewal, not a reactivation, once the grace is over', function () {
        $this->post(route('admin.clients.suspend', $this->business));
        $this->travelTo(new DateTimeImmutable('2027-01-10 09:00', new DateTimeZone('Africa/Harare')));

        $this->post(route('admin.clients.reactivate', $this->business))->assertSessionHasErrors('licence');
    });

    it('shows the licence, its history, the limits used and the monthly charge', function () {
        $this->put(route('admin.clients.add-ons', $this->business), ['add_ons' => ['fiscal']]);
        addDevice($this->business);
        addDevice($this->business, 'POS2');

        $this->get(route('admin.clients.show', $this->business))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clients/show')
                ->where('client.licence.plan', 'Shop')
                ->where('client.licence.plan_id', plan('shop')->id)
                ->where('client.licence.add_ons', ['fiscal'])
                ->where('client.licence.starts_on', '2026-12-01')
                ->where('client.licence.ends_on', '2026-12-31')
                ->where('client.licence.days_left', 30)
                ->where('client.usage.devices', ['used' => 2, 'max' => 3])
                // USD 10.00 x 1 shop + Fiscal USD 10.00 x 2 devices.
                ->where('client.monthly', 'USD 30.00')
                ->has('history', 2)
                ->where('history.0.version', 2)
                ->where('history.0.change', 'add_ons_changed')
                ->where('history.0.by', 'ZimOrbit Ops'));
    });

    it('is for operators only', function () {
        $owner = User::query()->where('phone', '+263772555111')->sole();

        $this->actingAs($owner)
            ->put(route('admin.clients.plan', $this->business), ['plan_id' => plan('business')->id])
            ->assertNotFound();

        expect(currentLicence($this->business)->version)->toBe(1);
    });
});

describe('the clients list', function () {
    beforeEach(function () {
        $this->actingAs($this->operator);

        // A second apart, so the list's order (oldest client first) is certain under the frozen clock.
        $this->ending = addClient(['business_name' => 'Ending Soon', 'trading_name' => 'Ending Soon', 'shop_code' => 'END1', 'owner_phone' => '0772555201', 'ends_on' => '2026-12-10']);
        $this->travel(1)->seconds();
        $this->later = addClient(['business_name' => 'Ends Later', 'trading_name' => 'Ends Later', 'shop_code' => 'LAT1', 'owner_phone' => '0772555202', 'ends_on' => '2027-06-30']);
        $this->travel(1)->seconds();
        $this->grace = addClient(['business_name' => 'In Grace', 'trading_name' => 'In Grace', 'shop_code' => 'GRC1', 'owner_phone' => '0772555203', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-28']);
        $this->travel(1)->seconds();
        $this->suspended = addClient(['business_name' => 'Suspended', 'trading_name' => 'Suspended', 'shop_code' => 'SUS1', 'owner_phone' => '0772555204']);
        $this->post(route('admin.clients.suspend', $this->suspended));
    });

    it('shows each client\'s plan, status and days left', function () {
        $this->get(route('admin.clients.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('clients', 4)
                ->where('clients.0.name', 'Ending Soon')
                ->where('clients.0.plan', 'Shop')
                ->where('clients.0.status', 'trial')
                ->where('clients.0.days_left', 9)
                ->where('clients.2.status', 'grace')
                ->where('clients.2.grace_days_left', 4)
                ->where('clients.3.status', 'suspended')
                ->where('counts', ['all' => 4, 'ending_soon' => 1, 'grace' => 1, 'suspended' => 1]));
    });

    it('filters by ending within 14 days, in grace and suspended', function (string $filter, string $name) {
        $this->get(route('admin.clients.index', ['filter' => $filter]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filter', $filter)
                ->has('clients', 1)
                ->where('clients.0.name', $name));
    })->with([
        ['ending_soon', 'Ending Soon'],
        ['grace', 'In Grace'],
        ['suspended', 'Suspended'],
    ]);

    it('shows basic health: active devices, last sync, last back-office visit, staff', function () {
        $device = addDevice($this->ending);
        inBusiness($this->ending, fn () => $device->forceFill(['last_sync_at' => now()->subHour()])->save());
        addMember($this->ending, User::factory()->create(), SystemRole::Cashier);
        inBusiness($this->ending, fn () => Membership::query()->oldest()->firstOrFail()->forceFill(['last_seen_at' => now()->subDays(2)])->save());
        app(TenantContext::class)->forget();

        $this->get(route('admin.clients.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('clients.0.health.devices', 1)
                ->where('clients.0.health.staff', 2)
                ->where('clients.0.health.last_sync_at', now()->subHour()->toIso8601String())
                ->where('clients.0.health.last_seen_at', now()->subDays(2)->toIso8601String()));
    });
});

it('records when someone last opened a business\'s back office', function () {
    $owner = User::factory()->withTwoFactor()->create();
    $business = createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)->get(route('dashboard'))->assertOk();
    $first = inBusiness($business, fn () => Membership::query()->sole()->last_seen_at);
    expect($first?->toIso8601String())->toBe(now()->toIso8601String());

    // Not written again within 15 minutes.
    $this->travel(10)->minutes();
    $this->get(route('dashboard'));
    expect(inBusiness($business, fn () => Membership::query()->sole()->last_seen_at)?->toIso8601String())->toBe($first->toIso8601String());

    $this->travel(10)->minutes();
    $this->get(route('dashboard'));
    expect(inBusiness($business, fn () => Membership::query()->sole()->last_seen_at)?->toIso8601String())->toBe(now()->toIso8601String());
});
