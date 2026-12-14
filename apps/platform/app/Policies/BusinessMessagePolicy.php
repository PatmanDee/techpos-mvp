<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * ADR 0032 part 9: messages to customers. Sending one goes with the
 * customer's record ("Manage customers"); the usage page (NOT-05) with
 * reports.
 */
class BusinessMessagePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ViewReports);
    }

    public function send(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers);
    }
}
