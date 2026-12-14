<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0026 part 9, ADR 0025 slice 11: exchanges on the till (RET-04). Off
 * until the till slice has been checked on the emulator and the tablet. The
 * till reads it from GET /api/v1/device. The server takes exchanges whether
 * or not it is on, since a till may have made one before it was turned off.
 */
final class TillExchange
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
