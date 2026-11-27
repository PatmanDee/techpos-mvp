<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Counter;
use App\Models\User;

/** DEV-04: counters inside a shop. */
class CounterPolicy extends BackOfficePolicy
{
    public function create(User $user): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }

    public function update(User $user, Counter $counter): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }

    public function archive(User $user, Counter $counter): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }
}
