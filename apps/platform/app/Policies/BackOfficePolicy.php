<?php

namespace App\Policies;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;

/**
 * Back-office policies decide with the person's membership in the current
 * business (ADR 0011, ADR 0014): its role's permissions, and whether it is
 * an owner. Domain rules (the last owner, locked shop codes...) stay in the
 * actions.
 */
abstract class BackOfficePolicy
{
    protected function membership(User $user): ?Membership
    {
        $membership = SetTenantContext::membership(request());

        return $membership !== null && $membership->user_id === $user->id && $membership->isActive()
            ? $membership
            : null;
    }

    protected function allows(User $user, Permission $permission): bool
    {
        return $this->membership($user)?->can($permission) ?? false;
    }

    protected function isOwner(User $user): bool
    {
        return $this->membership($user)?->role->isOwner() ?? false;
    }
}
