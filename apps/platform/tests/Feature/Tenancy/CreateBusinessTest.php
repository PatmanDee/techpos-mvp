<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;

/*
| ONB-02 to ONB-04, EMP-01, CUR-01.
*/

it('creates a business with its owner, system roles, first store and counter', function () {
    $owner = User::factory()->create();
    $business = createBusiness('Mbare Hardware', 'MBR1', $owner);
    inBusiness($business);

    $membership = Membership::query()->with('role')->sole();

    expect($membership->user_id)->toBe($owner->id)
        ->and($membership->role->key)->toBe(SystemRole::Owner)
        ->and(Role::query()->pluck('key')->map->value->sort()->values()->all())
        ->toBe(['accountant', 'cashier', 'manager', 'owner', 'stock_clerk'])
        ->and(Store::query()->sole()->code)->toBe('MBR1')
        ->and(Counter::query()->sole()->name)->toBe('Till 1');
});

it('enables USD and ZWG for pricing and ZAR for cash by default', function () {
    inBusiness(createBusiness());

    $currencies = BusinessCurrency::query()->orderBy('position')->get()
        ->map(fn ($c) => [$c->currency, $c->is_transaction_currency, $c->smallest_cash_minor])->all();

    expect($currencies)->toBe([
        ['USD', true, 100],
        ['ZWG', true, 100],
        ['ZAR', false, 100],
    ]);
});

it('gives each system role sensible permissions and limits', function () {
    inBusiness(createBusiness());
    $roles = Role::query()->get()->keyBy(fn ($r) => $r->key->value);

    expect($roles['owner']->grants(Permission::ManageBilling))->toBeTrue()
        ->and($roles['manager']->grants(Permission::ApproveOverrides))->toBeTrue()
        ->and($roles['manager']->grants(Permission::ManageBilling))->toBeFalse()
        ->and($roles['cashier']->grants(Permission::Sell))->toBeTrue()
        ->and($roles['cashier']->grants(Permission::VoidSale))->toBeFalse()
        ->and($roles['cashier']->limits['max_discount_percent'])->toBe('5')
        ->and($roles['accountant']->grants(Permission::ViewReports))->toBeTrue()
        ->and($roles['accountant']->grants(Permission::Sell))->toBeFalse();
});

it('writes an audit entry for the new business', function () {
    $owner = User::factory()->create();
    inBusiness(createBusiness('Audit Shop', owner: $owner));

    $entry = AuditLogEntry::query()->sole();

    expect($entry->action)->toBe('business.created')
        ->and($entry->actor_user_id)->toBe($owner->id)
        ->and($entry->after['name'])->toBe('Audit Shop');
});

it('lets one person belong to several businesses and list them', function () {
    $owner = User::factory()->create();
    createBusiness('First shop', 'ONE1', $owner);
    createBusiness('Second shop', 'TWO1', $owner);
    createBusiness('Someone else\'s shop', 'OTH1');

    app(TenantContext::class)->setUser($owner->id);

    expect(Membership::ownedByUserAcrossBusinesses($owner)->count())->toBe(2);
});

it('shows a person no memberships across businesses unless the context is theirs', function () {
    $owner = User::factory()->create();
    createBusiness('First shop', 'ONE1', $owner);

    app(TenantContext::class)->setUser(User::factory()->create()->id);

    expect(Membership::ownedByUserAcrossBusinesses($owner)->count())->toBe(0);
});

it('refuses invalid business details', function (Closure $data) {
    app(CreateBusiness::class)->handle(User::factory()->create(), $data());
})->with([
    'lowercase store code' => fn () => new NewBusiness('Shop', BusinessType::General, 'Main', 'hre1'),
    'store code too long' => fn () => new NewBusiness('Shop', BusinessType::General, 'Main', 'HARARE123'),
    'base currency not enabled for pricing' => fn () => new NewBusiness('Shop', BusinessType::General, 'Main', 'HRE1', baseCurrency: 'ZAR'),
    'VAT-registered without TIN' => fn () => new NewBusiness('Shop', BusinessType::General, 'Main', 'HRE1', vatRegistered: true, vatNumber: '220123456'),
])->throws(InvalidArgumentException::class);
