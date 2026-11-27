<?php

namespace App\Policies;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * EMP-02, EMP-05: anyone who manages staff may see the roles; only owners
 * make and change custom roles. System roles never change (ADR 0014).
 */
class RolePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageEmployees);
    }

    public function create(User $user): bool
    {
        return $this->isOwner($user);
    }

    public function update(User $user, Role $role): bool
    {
        return $this->isOwner($user) && $role->key === null;
    }

    public function archive(User $user, Role $role): bool
    {
        return $this->update($user, $role);
    }
}
