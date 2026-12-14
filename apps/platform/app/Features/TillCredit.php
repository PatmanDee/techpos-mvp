<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0033, ADR 0025 slice 16: the credit book on the till (CRD-01 to
 * CRD-03): Account on Pay up to the customer's limit, a manager's PIN to go
 * over it, the balance on the customer sheet and the receipt, and refunds
 * back to the account first. Off until the till slice has been checked on
 * the emulator and the tablet. The till reads it from GET /api/v1/device.
 * The server writes account entries whether or not it is on, since a till
 * may have sold on account before it was turned off.
 */
final class TillCredit
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
