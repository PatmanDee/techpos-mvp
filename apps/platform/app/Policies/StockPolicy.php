<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Models\User;

/**
 * ADR 0027: stock levels, movement history and adjustments, in a business
 * whose plan keeps stock (the Inventory module, ADR 0016). Anyone who works
 * with stock or products, or reads reports, may see stock; adjusting it
 * needs "Adjust stock" (EMP-05). Values need `costs.view` as well.
 *
 * Goods received (ADR 0028): receiving needs "Receive stock"; reversing a
 * receipt's lines takes stock out and moves costs, so it needs "Adjust
 * stock" as well.
 *
 * Stock counts (ADR 0029): setting up, starting, counting and finishing
 * need "Count stock"; seeing differences in review, asking for recounts,
 * reopening, posting and cancelling a started count need "Adjust stock"
 * (CNT-08: a manager's approval posts the corrections).
 */
class StockPolicy extends BackOfficePolicy
{
    private const array VIEWERS = [
        Permission::AdjustStock,
        Permission::CountStock,
        Permission::ReceiveStock,
        Permission::ManageCatalogue,
        Permission::ViewReports,
    ];

    public function viewAny(User $user): bool
    {
        if (! $this->keepsStock($user)) {
            return false;
        }

        foreach (self::VIEWERS as $permission) {
            if ($this->allows($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    public function adjust(User $user): bool
    {
        return $this->keepsStock($user) && $this->allows($user, Permission::AdjustStock);
    }

    public function receive(User $user): bool
    {
        return $this->keepsStock($user) && $this->allows($user, Permission::ReceiveStock);
    }

    public function reverse(User $user): bool
    {
        return $this->receive($user) && $this->allows($user, Permission::AdjustStock);
    }

    public function count(User $user): bool
    {
        return $this->keepsStock($user) && $this->allows($user, Permission::CountStock);
    }

    public function approveCount(User $user): bool
    {
        return $this->adjust($user);
    }

    public static function seesCosts(User $user): bool
    {
        return CataloguePolicy::seesCosts($user);
    }

    private function keepsStock(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null
            && in_array(Module::Inventory, app(Entitlements::class)->modules($membership->business_id), true);
    }
}
