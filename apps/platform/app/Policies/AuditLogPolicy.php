<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * LPV-03, ADR 0024: the Activity page. Owners have "View activity"; anyone
 * else only through a role the owner gives it to. Entries are only read.
 */
class AuditLogPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ViewActivity);
    }
}
