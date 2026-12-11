<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Models\User;

/**
 * SUP-01, ADR 0028: suppliers, in a business whose plan keeps stock (the
 * Inventory module). Whoever receives stock or manages products may list,
 * add, change, archive and restore them.
 */
class SupplierPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manage($user);
    }

    public function manage(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null
            && in_array(Module::Inventory, app(Entitlements::class)->modules($membership->business_id), true)
            && ($membership->can(Permission::ReceiveStock) || $membership->can(Permission::ManageCatalogue));
    }
}
