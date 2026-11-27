<?php

namespace App\Policies;

use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Models\User;

/**
 * PRD-01, PRD-09, ADR 0017: products, categories and price levels. Managed
 * with `catalogue.manage`, by a business whose plan sells or keeps stock
 * (ADR 0016). Cost prices also need `costs.view`.
 */
class CataloguePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function update(User $user): bool
    {
        return $this->manages($user);
    }

    public function archive(User $user): bool
    {
        return $this->manages($user);
    }

    public function restore(User $user): bool
    {
        return $this->manages($user);
    }

    public static function seesCosts(User $user): bool
    {
        return (new self)->allows($user, Permission::ViewCostPrices);
    }

    private function manages(User $user): bool
    {
        $membership = $this->membership($user);

        if ($membership === null || ! $membership->can(Permission::ManageCatalogue)) {
            return false;
        }

        $modules = app(Entitlements::class)->modules($membership->business_id);

        return in_array(Module::Selling, $modules, true) || in_array(Module::Inventory, $modules, true);
    }
}
