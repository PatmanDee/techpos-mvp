<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Domain\Payments\Models\PaymentMethod;
use App\Models\User;

/**
 * PAY-01 to PAY-12, CUR-09, ADR 0019: payment methods, their prices and
 * fee rules. Managed with `payments.manage` (owners by default; it may be
 * given to a custom role), by a business whose plan sells (ADR 0016).
 */
class PaymentMethodPolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function view(User $user, PaymentMethod $method): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function update(User $user, PaymentMethod $method): bool
    {
        return $this->manages($user);
    }

    private function manages(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null
            && $membership->can(Permission::ManagePayments)
            && app(Entitlements::class)->has($membership->business_id, Module::Selling);
    }
}
