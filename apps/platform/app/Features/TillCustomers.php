<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0031, ADR 0025 slice 14: customers on the till (CUS-01 to CUS-04):
 * finding one, quick-adding one with consent, and attaching them to a
 * sale. Off until the till slice has been checked on the emulator and the
 * tablet. The till reads it from GET /api/v1/device. The server takes
 * customers and consents whether or not it is on, since a till may have
 * added one before it was turned off.
 */
final class TillCustomers
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
