<?php

namespace App\Domain\Customers;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerGroup;

/**
 * CUS-04, POS-12, ADR 0031: the price level a customer buys at. Their own
 * level, else their group's, else Retail (null). An archived level or
 * group counts as none. A customer merged into another buys at that
 * customer's level. The till works this out the same way
 * (src/customers/customers.ts). Reads the current business.
 */
final class CustomerPriceLevel
{
    public function of(Customer $customer): ?string
    {
        if ($customer->merged_into_id !== null) {
            $root = Customer::query()->find($customer->merged_into_id);

            return $root === null ? null : $this->of($root);
        }

        $level = $this->active($customer->price_level_id);

        if ($level !== null) {
            return $level;
        }

        if ($customer->customer_group_id === null) {
            return null;
        }

        $group = CustomerGroup::query()->active()->find($customer->customer_group_id);

        return $group === null ? null : $this->active($group->price_level_id);
    }

    private function active(?string $levelId): ?string
    {
        if ($levelId === null) {
            return null;
        }

        $id = PriceLevel::query()->whereKey($levelId)->whereNull('archived_at')->value('id');

        return is_string($id) ? $id : null;
    }
}
