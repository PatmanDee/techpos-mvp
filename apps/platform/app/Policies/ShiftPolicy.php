<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * ADR 0034: shifts in the back office. The list and a shift's summary are
 * reports ("See reports"). Closing a shift from the office, with no count,
 * takes "Approve others", which Owner and Manager hold.
 */
class ShiftPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ViewReports);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function close(User $user): bool
    {
        return $this->allows($user, Permission::ViewReports) && $this->allows($user, Permission::ApproveOverrides);
    }
}
