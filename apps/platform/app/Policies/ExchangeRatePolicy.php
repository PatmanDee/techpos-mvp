<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Models\User;

/**
 * CUR-02, ADR 0018: the shop's exchange rates. Set with `rates.manage`
 * (owners and managers by default), by a business whose plan sells
 * (ADR 0016).
 */
class ExchangeRatePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    private function manages(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null
            && $membership->can(Permission::ManageRates)
            && app(Entitlements::class)->has($membership->business_id, Module::Selling);
    }
}
