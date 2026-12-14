<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * CUS-01 to CUS-05, ADR 0031: customers and customer groups in the back
 * office. "Manage customers" lists, adds, changes, archives, restores,
 * records consent and downloads a customer's data. Erasing one cannot be
 * undone, so it needs "Erase a customer's details", which only the Owner
 * role holds.
 */
class CustomerPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers);
    }

    public function manage(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers);
    }

    public function erase(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers) && $this->allows($user, Permission::EraseCustomers);
    }
}
