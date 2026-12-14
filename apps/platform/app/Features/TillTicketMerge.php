<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0030 part 6b, ADR 0025 slice 13: merging and splitting open tickets
 * on the till (TKT-02). Off until the till slice has been checked on the
 * emulator and the tablet; the till shows it only while TillOpenTickets is
 * on too. The till reads it from GET /api/v1/device. The server takes
 * merges and splits whether or not it is on, since a till may have made
 * one before it was turned off.
 */
final class TillTicketMerge
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
