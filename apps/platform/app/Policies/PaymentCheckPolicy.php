<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Payments\PaymentChecking;
use App\Models\User;

/**
 * PAY-11, ADR 0036: seeing and deciding electronic payments, on a plan with
 * Payments and with the feature on. Whose own payments a person may decide
 * is a rule of App\Domain\Payments\Actions\DecidePayment.
 */
class PaymentCheckPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null
            && $membership->can(Permission::ReconcilePayments)
            && app(PaymentChecking::class)->isOn($membership->business);
    }
}
