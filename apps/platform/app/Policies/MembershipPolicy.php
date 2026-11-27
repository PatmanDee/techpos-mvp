<?php

namespace App\Policies;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * ONB-07, EMP-01, EMP-03: staff. Only an owner may change anything about an
 * owner (ADR 0010).
 */
class MembershipPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageEmployees);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, Permission::ManageEmployees);
    }

    public function update(User $user, Membership $employee): bool
    {
        return $this->allows($user, Permission::ManageEmployees)
            && (! $employee->role->isOwner() || $this->isOwner($user));
    }

    public function setPin(User $user, Membership $employee): bool
    {
        return $this->update($user, $employee);
    }

    public function deactivate(User $user, Membership $employee): bool
    {
        return $this->update($user, $employee);
    }
}
