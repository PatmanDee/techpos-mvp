<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Models\User;

/** CUR-01: the currencies a business accepts. */
class BusinessCurrencyPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }

    public function update(User $user): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }
}
