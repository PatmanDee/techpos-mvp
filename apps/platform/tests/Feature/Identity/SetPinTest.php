<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Actions\SetPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/*
| EMP-03, EMP-07, ADR 0005: owners and managers add staff and set PINs.
| A PIN is unique within the business because it identifies the employee.
*/

beforeEach(function () {
    $this->ownerUser = User::factory()->create();
    $this->business = createBusiness(owner: $this->ownerUser);
    inBusiness($this->business);

    $this->owner = Membership::query()->sole();
    $this->addEmployee = fn (string $name, string $phone, SystemRole $role, ?Membership $by = null) => app(AddEmployee::class)
        ->handle($by ?? $this->owner, $name, $phone, $role);
});

it('adds an employee by phone without a password, and sets their PIN', function () {
    $cashier = ($this->addEmployee)('Rudo Cashier', '0782000001', SystemRole::Cashier);

    app(SetPin::class)->handle($this->owner, $cashier, '4821');

    $cashier->refresh();
    expect($cashier->user->phone)->toBe('+263782000001')
        ->and($cashier->user->password)->toBeNull()
        ->and($cashier->role->key)->toBe(SystemRole::Cashier)
        ->and($cashier->pin_hash)->toStartWith('pbkdf2_sha256$')
        ->and(app(PinHasher::class)->verify('4821', $cashier->pin_hash))->toBeTrue()
        ->and($cashier->pin_set_at)->not->toBeNull();
});

it('reuses the existing person when the phone is already registered, without renaming them', function () {
    $existing = User::factory()->create(['phone' => '+263782000001', 'name' => 'Rudo M.']);

    $membership = ($this->addEmployee)('Someone Else', '0782000001', SystemRole::Cashier);

    expect($membership->user_id)->toBe($existing->id)
        ->and($existing->refresh()->name)->toBe('Rudo M.');
});

it('refuses a PIN already used by someone else in the same business', function () {
    $a = ($this->addEmployee)('A', '0782000001', SystemRole::Cashier);
    $b = ($this->addEmployee)('B', '0782000002', SystemRole::Cashier);

    app(SetPin::class)->handle($this->owner, $a, '4821');
    app(SetPin::class)->handle($this->owner, $b, '4821');
})->throws(ValidationException::class, 'already in use');

it('allows the same PIN in different businesses', function () {
    $a = ($this->addEmployee)('A', '0782000001', SystemRole::Cashier);
    app(SetPin::class)->handle($this->owner, $a, '4821');

    $otherOwner = User::factory()->create();
    $other = createBusiness('Other', 'OTH1', $otherOwner);
    inBusiness($other);
    $otherOwnerMembership = Membership::query()->sole();

    app(SetPin::class)->handle($otherOwnerMembership, $otherOwnerMembership, '4821');

    expect($otherOwnerMembership->refresh()->pin_hash)->not->toBeNull();
});

it('refuses obvious or malformed PINs', function (string $pin) {
    app(SetPin::class)->handle($this->owner, $this->owner, $pin);
})->with(['1234', '0000', '12345', 'abcd'])->throws(ValidationException::class);

it('lets a manager set a cashier\'s PIN but not the owner\'s', function () {
    $manager = ($this->addEmployee)('M', '0782000003', SystemRole::Manager);
    $cashier = ($this->addEmployee)('C', '0782000004', SystemRole::Cashier);

    app(SetPin::class)->handle($manager, $cashier, '4821');
    expect($cashier->refresh()->pin_hash)->not->toBeNull();

    app(SetPin::class)->handle($manager, $this->owner, '7305');
})->throws(AuthorizationException::class);

it('does not let a cashier set PINs or add staff', function (string $what) {
    $cashier = ($this->addEmployee)('C', '0782000004', SystemRole::Cashier);

    $what === 'pin'
        ? app(SetPin::class)->handle($cashier, $cashier, '4821')
        : ($this->addEmployee)('X', '0782000005', SystemRole::Cashier, $cashier);
})->with(['pin', 'employee'])->throws(AuthorizationException::class);

it('does not let a manager create an owner', function () {
    $manager = ($this->addEmployee)('M', '0782000003', SystemRole::Manager);

    ($this->addEmployee)('Usurper', '0782000009', SystemRole::Owner, $manager);
})->throws(AuthorizationException::class);

it('audits PIN changes without ever recording the PIN', function () {
    $cashier = ($this->addEmployee)('C', '0782000004', SystemRole::Cashier);
    app(SetPin::class)->handle($this->owner, $cashier, '4821');

    $entry = AuditLogEntry::query()->where('action', 'employee.pin_set')->sole();

    expect($entry->subject_id)->toBe($cashier->id)
        ->and(json_encode($entry->toArray()))->not->toContain('4821');
});
