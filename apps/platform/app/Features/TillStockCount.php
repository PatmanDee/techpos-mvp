<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0029 part 4b, ADR 0025 slice 10: counting stock on the till (CNT-02,
 * CNT-03). Off until the till slice has been checked on the tablet. The till
 * reads it from GET /api/v1/device, together with the Inventory module.
 */
final class TillStockCount
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
