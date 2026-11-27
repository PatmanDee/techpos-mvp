<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;

/** ONB-04, LOC-01: shops, and the counters inside them. */
class StorePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }

    public function update(User $user, Store $store): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }

    public function archive(User $user, Store $store): bool
    {
        return $this->allows($user, Permission::ManageSettings);
    }
}
