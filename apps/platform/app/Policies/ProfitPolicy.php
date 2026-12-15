<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Models\User;

/**
 * EXP-03, ADR 0035: the profit page shows what goods cost, so it takes both
 * "See reports" and "See cost prices", on a plan with Insights.
 */
class ProfitPolicy extends BackOfficePolicy
{
    public function view(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null
            && $membership->can(Permission::ViewReports)
            && $membership->can(Permission::ViewCostPrices)
            && app(Entitlements::class)->has($membership->business_id, Module::Insights);
    }
}
