<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/**
 * ADR 0032: store credit in the back office. A customer's balance is seen
 * with their record ("Manage customers"); the liability report (WAL-05) by
 * anyone who reads reports or manages customers. Adjusting needs "Adjust a
 * customer's store credit" as well, which Owner and Manager hold.
 */
class WalletEntryPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers) || $this->allows($user, Permission::ViewReports);
    }

    public function adjust(User $user): bool
    {
        return $this->allows($user, Permission::ManageCustomers) && $this->allows($user, Permission::AdjustWallets);
    }
}
