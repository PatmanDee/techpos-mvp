<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Models\User;

/**
 * EXP-01, ADR 0035: expenses in the back office, on a plan with Insights.
 * "Record and reverse expenses" records, reverses and sees them; "See
 * reports" sees them.
 */
class ExpensePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasInsights($user) && ($this->allows($user, Permission::ManageExpenses) || $this->allows($user, Permission::ViewReports));
    }

    public function manage(User $user): bool
    {
        return $this->hasInsights($user) && $this->allows($user, Permission::ManageExpenses);
    }

    private function hasInsights(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null && app(Entitlements::class)->has($membership->business_id, Module::Insights);
    }
}
