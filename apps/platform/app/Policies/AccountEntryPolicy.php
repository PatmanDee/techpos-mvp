<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * ADR 0033: the credit book in the back office. A customer's account is
 * seen with their record ("Manage customers"); the aging report (CRD-06) by
 * anyone who reads reports or manages customers. Changing terms, recording
 * payments, adjusting and opening balances need "Manage credit" as well,
 * which Owner and Manager hold.
 */
class AccountEntryPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers) || $this->allows($user, Permission::ViewReports);
    }

    public function manage(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers) && $this->allows($user, Permission::ManageCredit);
    }
}
