<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Business;
use App\Models\User;

/** ONB-02: the business details. */
class BusinessPolicy extends BackOfficePolicy
{
    public function update(User $user, Business $business): bool
    {
        return $this->allows($user, Permission::ManageSettings)
            && $this->membership($user)?->business_id === $business->id;
    }
}
