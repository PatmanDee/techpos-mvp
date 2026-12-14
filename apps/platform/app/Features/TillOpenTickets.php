<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0030, ADR 0025 slice 12: open tickets on the till (TKT-01 to TKT-03).
 * Off until the till slice has been checked on the emulator and the
 * tablet. The till reads it from GET /api/v1/device. The server takes
 * tickets whether or not it is on, since a till may have saved one before
 * it was turned off.
 */
final class TillOpenTickets
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
