<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Actions\SuggestPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ONB-07, EMP-01, EMP-03, ADR 0005, ADR 0010: staff are added by phone with
| a role, get a 4-digit PIN through SetPin, may change role, and are
| deactivated rather than deleted. Owners are protected: only an owner may
| add, change or deactivate an owner, and the business always keeps one.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

function roleId(SystemRole $role): string
{
    return inBusiness(test()->business, fn () => Role::query()->where('key', $role)->sole()->id);
}

function membershipOf(User $user): Membership
{
    return inBusiness(test()->business, fn () => Membership::query()->with('role')->where('user_id', $user->id)->sole());
}

it('lists the staff and the roles the person may give', function () {
    $cashier = User::factory()->create(['name' => 'Chipo Dube', 'phone' => '+263772000111']);
    addMember($this->business, $cashier, SystemRole::Cashier);

    $this->get(route('business.employees.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/employees/index')
            ->has('employees', 2)
            ->where('employees.0.name', 'Tendai Moyo')
            ->where('employees.0.role', 'Owner')
            ->where('employees.0.is_owner', true)
            ->where('employees.0.is_you', true)
            ->where('employees.0.has_pin', false)
            ->where('employees.1.name', 'Chipo Dube')
            ->where('employees.1.phone', '+263772000111')
            ->where('employees.1.active', true)
            ->has('roles', 5)
            ->where('roles.0.name', 'Owner'));
});

it('adds a person by phone with a role', function () {
    $this->post(route('business.employees.store'), ['name' => 'Chipo Dube', 'phone' => '0772 000 111', 'role_id' => roleId(SystemRole::Cashier)])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.employees.index'));

    $chipo = User::query()->where('phone', '+263772000111')->sole();

    expect($chipo->password)->toBeNull()
        ->and(membershipOf($chipo)->role->key)->toBe(SystemRole::Cashier)
        ->and(audited($this->business, 'employee.added')->after)->toEqual(['user_id' => $chipo->id, 'role' => 'Cashier']);
});

it('explains what is wrong with a new employee', function (array $input, string $field) {
    addMember($this->business, User::factory()->create(['phone' => '+263772000111']));

    $this->post(route('business.employees.store'), array_merge(
        ['name' => 'Chipo', 'phone' => '0772000999', 'role_id' => roleId(SystemRole::Cashier)],
        $input,
    ))->assertSessionHasErrors($field);
})->with([
    'bad phone' => [['phone' => '12345'], 'phone'],
    'already here' => [['phone' => '0772000111'], 'phone'],
    'no name' => [['name' => ''], 'name'],
    'unknown role' => [['role_id' => '01960000-0000-7000-8000-000000000000'], 'role_id'],
]);

it('lets a manager add staff but not owners', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);
    $this->actingAs($manager);

    $this->get(route('business.employees.index'))
        ->assertInertia(fn (Assert $page) => $page->has('roles', 4)->where('roles.0.name', 'Manager'));

    $this->post(route('business.employees.store'), ['name' => 'New owner', 'phone' => '0772000222', 'role_id' => roleId(SystemRole::Owner)])
        ->assertSessionHasErrors('role_id');

    $this->post(route('business.employees.store'), ['name' => 'New cashier', 'phone' => '0772000333', 'role_id' => roleId(SystemRole::Cashier)])
        ->assertSessionHasNoErrors();
});

it('sets and resets a PIN through SetPin', function () {
    $cashier = User::factory()->create();
    $membership = addMember($this->business, $cashier, SystemRole::Cashier);

    $this->put(route('business.employees.pin', $membership), ['pin' => '4821'])->assertSessionHasNoErrors();
    $first = membershipOf($cashier)->pin_hash;

    $this->put(route('business.employees.pin', $membership), ['pin' => '3906'])->assertSessionHasNoErrors();

    expect(membershipOf($cashier)->pin_hash)->not->toBeNull()->not->toBe($first)
        ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'employee.pin_set')->count()))->toBe(2);
});

it('refuses weak and duplicate PINs', function () {
    $owner = membershipOf($this->owner);
    $cashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);

    $this->put(route('business.employees.pin', $owner), ['pin' => '4821'])->assertSessionHasNoErrors();

    $this->put(route('business.employees.pin', $cashier), ['pin' => '1234'])->assertSessionHasErrors('pin');
    $this->put(route('business.employees.pin', $cashier), ['pin' => '48211'])->assertSessionHasErrors('pin');
    $this->put(route('business.employees.pin', $cashier), ['pin' => '4821'])->assertSessionHasErrors('pin');
});

it('keeps a manager from touching an owner', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);
    $owner = membershipOf($this->owner);
    $this->actingAs($manager);

    $this->put(route('business.employees.pin', $owner), ['pin' => '4821'])->assertForbidden();
    $this->put(route('business.employees.update', $owner), ['role_id' => roleId(SystemRole::Cashier)])->assertForbidden();
    $this->post(route('business.employees.deactivate', $owner))->assertForbidden();
});

it('changes a role and audits it', function () {
    $cashier = addMember($this->business, User::factory()->create(), SystemRole::Cashier);

    $this->put(route('business.employees.update', $cashier), ['role_id' => roleId(SystemRole::Manager)])
        ->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => $cashier->fresh()->load('role')->role->key))->toBe(SystemRole::Manager)
        ->and(audited($this->business, 'employee.role_changed'))
        ->before->toEqual(['role' => 'Cashier'])
        ->after->toEqual(['role' => 'Manager']);
});

it('never leaves the business without an active owner', function () {
    $owner = membershipOf($this->owner);

    $this->put(route('business.employees.update', $owner), ['role_id' => roleId(SystemRole::Manager)])
        ->assertSessionHasErrors('role_id');

    $second = User::factory()->withTwoFactor()->create();
    addMember($this->business, $second, SystemRole::Owner);

    $this->put(route('business.employees.update', $owner), ['role_id' => roleId(SystemRole::Manager)])
        ->assertSessionHasNoErrors();
});

it('deactivates a person, clears their PIN and closes the back office to them', function () {
    $manager = User::factory()->create();
    $membership = addMember($this->business, $manager, SystemRole::Manager);
    $this->put(route('business.employees.pin', $membership), ['pin' => '4821']);

    $this->post(route('business.employees.deactivate', $membership))->assertSessionHasNoErrors();

    expect(membershipOf($manager))
        ->deactivated_at->not->toBeNull()
        ->pin_hash->toBeNull()
        ->pin_lookup->toBeNull()
        ->and(audited($this->business, 'employee.deactivated')->subject_id)->toBe($membership->id);

    $this->actingAs($manager)->get(route('dashboard'))->assertRedirect(route('onboarding.create'));

    // The PIN is free again.
    $other = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    $this->actingAs($this->owner)
        ->put(route('business.employees.pin', $other), ['pin' => '4821'])
        ->assertSessionHasNoErrors();
});

it('does not let a person deactivate themselves', function () {
    $this->post(route('business.employees.deactivate', membershipOf($this->owner)))
        ->assertSessionHasErrors('employee');
});

it('does not change a deactivated person', function () {
    $membership = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    $this->post(route('business.employees.deactivate', $membership));

    $this->put(route('business.employees.pin', $membership), ['pin' => '4821'])->assertSessionHasErrors('employee');
    $this->put(route('business.employees.update', $membership), ['role_id' => roleId(SystemRole::Manager)])->assertSessionHasErrors('employee');
});

it('is only for people who manage employees', function () {
    $accountant = User::factory()->create();
    addMember($this->business, $accountant, SystemRole::Accountant);
    $this->actingAs($accountant);

    $this->get(route('business.employees.index'))->assertForbidden();
    $this->post(route('business.employees.store'), ['name' => 'X', 'phone' => '0772000444', 'role_id' => roleId(SystemRole::Cashier)])->assertForbidden();
});

it('cannot reach another business\'s staff', function () {
    $other = createBusiness('Other', 'OTH1');
    $theirs = addMember($other, User::factory()->create(), SystemRole::Cashier);

    $this->put(route('business.employees.pin', $theirs), ['pin' => '4821'])->assertNotFound();
    $this->put(route('business.employees.update', $theirs), ['role_id' => roleId(SystemRole::Manager)])->assertNotFound();
    $this->post(route('business.employees.deactivate', $theirs))->assertNotFound();

    expect(inBusiness($other, fn () => $theirs->fresh()->deactivated_at))->toBeNull();
});

it('suggests a PIN that follows the rules and nobody here uses', function () {
    $owner = membershipOf($this->owner);
    $this->put(route('business.employees.pin', $owner), ['pin' => '2580']);

    $tries = ['1234', '2580', '3917'];
    app()->instance(SuggestPin::class, new SuggestPin(app(PinHasher::class), app(TenantContext::class), function () use (&$tries): string {
        return array_shift($tries) ?? '0000';
    }));

    $this->getJson(route('business.employees.pin-suggestion'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['pin' => '3917']);
});

it('only suggests PINs to people who manage employees', function () {
    $accountant = User::factory()->create();
    addMember($this->business, $accountant, SystemRole::Accountant);

    $this->actingAs($accountant)->getJson(route('business.employees.pin-suggestion'))->assertForbidden();
});

it('sets the PIN while adding a person, or adds nobody', function () {
    $this->post(route('business.employees.store'), ['name' => 'Weak', 'phone' => '0772000666', 'role_id' => roleId(SystemRole::Cashier), 'pin' => '1111'])
        ->assertSessionHasErrors('pin');

    expect(User::query()->where('phone', '+263772000666')->exists())->toBeFalse();

    $this->post(route('business.employees.store'), ['name' => 'Chipo', 'phone' => '0772000666', 'role_id' => roleId(SystemRole::Cashier), 'pin' => '3917'])
        ->assertSessionHasNoErrors();

    expect(membershipOf(User::query()->where('phone', '+263772000666')->sole())->pin_hash)->not->toBeNull()
        ->and(audited($this->business, 'employee.pin_set'))->not->toBeNull();
});

it('adds a cashier without a phone number, for tablets that only use PINs', function () {
    $this->post(route('business.employees.store'), ['name' => 'Rudo', 'phone' => '', 'role_id' => roleId(SystemRole::Cashier), 'pin' => '3917'])
        ->assertSessionHasNoErrors();

    $rudo = User::query()->where('name', 'Rudo')->sole();

    expect($rudo->phone)->toBeNull()
        ->and($rudo->password)->toBeNull()
        ->and(membershipOf($rudo)->pin_hash)->not->toBeNull();

    $this->get(route('business.employees.index'))
        ->assertInertia(fn (Assert $page) => $page->where('employees.1.phone', null));
});

it('still needs a phone for anyone who may open the back office', function () {
    $this->post(route('business.employees.store'), ['name' => 'Manager', 'phone' => '', 'role_id' => roleId(SystemRole::Manager)])
        ->assertSessionHasErrors('phone');
});
