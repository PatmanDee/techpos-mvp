<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0027 part 8, ADR 0025: the Stock tab on the till (look up and adjust
 * stock, add or remove only). Off until the till slice has been checked on
 * the tablet. The till reads it from GET /api/v1/device, together with the
 * Inventory module.
 */
final class TillStock
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
