<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0034, ADR 0025 slice 17: shifts and cash-up on the till (SHF-01,
 * SHF-02, SHF-04 to SHF-08, SHF-10): opening with a float, pay in and out,
 * drops, no-sale, the blind count and the close with its approval. Off
 * until the till slice has been checked on the emulator and the tablet.
 * The till reads it from GET /api/v1/device. While it is on, a sale that
 * arrives without a shift is flagged no_shift; the server records shifts
 * whether or not it is on.
 */
final class TillShifts
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
