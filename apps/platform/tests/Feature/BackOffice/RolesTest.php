<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| EMP-01, EMP-02, EMP-05: system roles are shown as they are; owners make
| custom roles from the permission matrix, with a maximum discount and a
| refund limit in the base currency. Billing stays with owners. Every
| change is audited (ADR 0014).
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

function newRole(array $overrides = []): array
{
    return array_merge([
        'name' => 'Supervisor',
        'permissions' => ['backoffice.access', 'sales.sell', 'sales.void', 'devices.manage'],
        'max_discount_percent' => '10',
        'refund_limit' => '20.00',
    ], $overrides);
}

function customRole(): Role
{
    return inBusiness(test()->business, fn () => Role::query()->whereNull('key')->sole());
}

it('lists the system roles and the permission matrix', function () {
    $this->get(route('business.roles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/roles/index')
            ->has('roles', 5)
            ->where('roles.0.name', 'Owner')
            ->where('roles.0.system', true)
            ->where('roles.0.members', 1)
            ->where('roles.2.name', 'Cashier')
            ->where('roles.2.permissions', ['sales.sell', 'sales.discount', 'credit.sell', 'shifts.run'])
            ->where('roles.2.limits', ['max_discount_percent' => '5', 'refund_limit' => '0.00'])
            ->where('roles.1.limits.refund_limit', null)
            ->where('baseCurrency', 'USD')
            ->where('canEdit', true)
            ->has('permissionGroups', 3));
});

it('creates a custom role with permissions and limits', function () {
    $this->post(route('business.roles.store'), newRole())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.roles.index'));

    expect(customRole())
        ->name->toBe('Supervisor')
        ->permissions->toBe(['sales.sell', 'sales.void', 'backoffice.access', 'devices.manage'])
        ->limits->toEqual(['max_discount_percent' => '10', 'refund_limit_minor' => 2000])
        ->and(audited($this->business, 'role.created')->after)->toEqual([
            'name' => 'Supervisor',
            'permissions' => ['sales.sell', 'sales.void', 'backoffice.access', 'devices.manage'],
            'limits' => ['max_discount_percent' => '10', 'refund_limit_minor' => 2000],
        ]);
});

it('treats an empty refund limit as no limit', function () {
    $this->post(route('business.roles.store'), newRole(['refund_limit' => null, 'max_discount_percent' => '12.50']))
        ->assertSessionHasNoErrors();

    expect(customRole()->limits)->toEqual(['max_discount_percent' => '12.5', 'refund_limit_minor' => null]);
});

it('explains what is wrong with a role', function (array $input, string $field) {
    $this->post(route('business.roles.store'), newRole($input))->assertSessionHasErrors($field);
})->with([
    'name of a system role' => [['name' => 'Cashier'], 'name'],
    'no name' => [['name' => ''], 'name'],
    'unknown permission' => [['permissions' => ['sales.sell', 'rockets.launch']], 'permissions.1'],
    'billing is for owners' => [['permissions' => ['billing.manage']], 'permissions.0'],
    'discount above 100' => [['max_discount_percent' => '101'], 'max_discount_percent'],
    'negative discount' => [['max_discount_percent' => '-1'], 'max_discount_percent'],
    'discount too precise' => [['max_discount_percent' => '5.555'], 'max_discount_percent'],
    'negative refund limit' => [['refund_limit' => '-1'], 'refund_limit'],
    'refund limit below a cent' => [['refund_limit' => '0.001'], 'refund_limit'],
    'refund limit as a float' => [['refund_limit' => 20.5], 'refund_limit'],
]);

it('updates a custom role and audits the change', function () {
    $this->post(route('business.roles.store'), newRole());
    $role = customRole();

    $this->put(route('business.roles.update', $role), newRole(['name' => 'Shift lead', 'permissions' => ['sales.sell'], 'max_discount_percent' => '0']))
        ->assertSessionHasNoErrors();

    expect(customRole())->name->toBe('Shift lead')->permissions->toBe(['sales.sell'])
        ->and(audited($this->business, 'role.updated'))
        ->before->toMatchArray(['name' => 'Supervisor', 'permissions' => ['sales.sell', 'sales.void', 'backoffice.access', 'devices.manage']])
        ->after->toMatchArray(['name' => 'Shift lead', 'permissions' => ['sales.sell']]);
});

it('does not change system roles', function () {
    $cashier = inBusiness($this->business, fn () => Role::query()->where('key', SystemRole::Cashier)->sole());

    $this->put(route('business.roles.update', $cashier), newRole(['name' => 'Cashier']))->assertForbidden();
    $this->post(route('business.roles.archive', $cashier))->assertForbidden();
});

it('archives a custom role nobody holds, and no longer offers it', function () {
    $this->post(route('business.roles.store'), newRole());
    $role = customRole();
    $member = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    $this->put(route('business.employees.update', $member), ['role_id' => $role->id])->assertSessionHasNoErrors();

    $this->post(route('business.roles.archive', $role))->assertSessionHasErrors('role');

    $this->put(route('business.employees.update', $member), ['role_id' => inBusiness($this->business, fn () => Role::query()->where('key', SystemRole::Cashier)->sole()->id)]);
    $this->post(route('business.roles.archive', $role))->assertSessionHasNoErrors();

    expect(customRole()->archived_at)->not->toBeNull()
        ->and(audited($this->business, 'role.archived')->subject_id)->toBe($role->id);

    $this->post(route('business.employees.store'), ['name' => 'New', 'phone' => '0772000555', 'role_id' => $role->id])
        ->assertSessionHasErrors('role_id');
});

it('gives the holder of a custom role exactly its permissions', function () {
    $this->post(route('business.roles.store'), newRole());
    $supervisor = User::factory()->create();
    $member = addMember($this->business, $supervisor, SystemRole::Cashier);
    $this->put(route('business.employees.update', $member), ['role_id' => customRole()->id]);

    $this->actingAs($supervisor);
    $this->get(route('business.devices.index'))->assertOk();
    $this->get(route('business.employees.index'))->assertForbidden();
    $this->get(route('business.shops.index'))->assertForbidden();
});

it('lets managers see roles but only owners change them', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);
    $this->actingAs($manager);

    $this->get(route('business.roles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
    $this->post(route('business.roles.store'), newRole())->assertForbidden();

    expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'role.created')->exists()))->toBeFalse();
});

it('cannot reach another business\'s roles', function () {
    $other = createBusiness('Other', 'OTH1');
    $theirs = inBusiness($other, fn () => Role::query()->create(['name' => 'Theirs', 'permissions' => [], 'limits' => SystemRole::Cashier->limits()]));

    $this->put(route('business.roles.update', $theirs), newRole())->assertNotFound();
    $this->post(route('business.roles.archive', $theirs))->assertNotFound();
});
