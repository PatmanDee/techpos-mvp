<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * RET-02, ADR 0026, WAL-03, ADR 0032: refunds to the customer's store
 * credit wallet. On since Stage 6 slice 2 brought the wallet; a business
 * it is turned off for keeps any wallet payout uploaded and flags it. The
 * till reads it from GET /api/v1/device.
 */
final class RefundToWallet
{
    public function resolve(Business $business): bool
    {
        return true;
    }
}
