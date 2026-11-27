<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Identity\SystemRole;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Limit;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * ONB-07, EMP-01: adds a person to the current business by phone number.
 * An existing person is reused (and never renamed); a new one is created
 * without a password, because staff only need a PIN on registered devices.
 * A PIN may be given at the same time; if SetPin refuses it, nobody is added.
 * Staff who only use a PIN on a tablet need no phone number (ADR 0015);
 * anyone whose role opens the back office does, because they sign in with it.
 * The plan limits how many active people a business has (ADR 0016).
 */
final readonly class AddEmployee
{
    public function __construct(
        private Audit $audit,
        private SetPin $setPin,
        private Entitlements $entitlements,
        private TenantContext $tenant,
    ) {}

    public function handle(Membership $actor, string $name, ?string $phone, SystemRole|Role $role, ?string $pin = null): Membership
    {
        if (! $actor->can(Permission::ManageEmployees)) {
            throw new AuthorizationException(__('You may not add staff.'));
        }

        $role = $role instanceof Role ? $role : Role::query()->where('key', $role)->firstOrFail();

        if ($role->archived_at !== null) {
            throw ValidationException::withMessages(['role_id' => __('Choose a role that is in use.')]);
        }

        if ($role->isOwner() && ! $actor->role->isOwner()) {
            throw new AuthorizationException(__('Only an owner may add another owner.'));
        }

        $parsed = null;

        if ($phone === null || trim($phone) === '') {
            if ($role->grants(Permission::AccessBackOffice)) {
                throw ValidationException::withMessages(['phone' => __('Anyone who opens the back office needs a phone number to sign in with.')]);
            }
        } else {
            try {
                $parsed = PhoneNumber::parse($phone);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['phone' => __('Enter a valid mobile number.')]);
            }
        }

        return DB::transaction(function () use ($actor, $name, $parsed, $role, $pin): Membership {
            $this->entitlements->ensureCanAdd($this->tenant->requireBusinessId(), Limit::Staff);

            $user = $parsed === null
                ? User::query()->create(['name' => $name])
                : User::query()->firstOrCreate(['phone' => $parsed->e164], ['name' => $name]);

            if (Membership::query()->where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['phone' => __('This person already works here.')]);
            }

            $membership = Membership::query()->create(['user_id' => $user->id, 'role_id' => $role->id]);

            $this->audit->record('employee.added', $membership, after: ['user_id' => $user->id, 'role' => $role->name]);

            if ($pin !== null) {
                $this->setPin->handle($actor, $membership->setRelation('role', $role), $pin);
            }

            return $membership;
        });
    }
}
