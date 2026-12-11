<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * RET-02, ADR 0026: refunds to the customer's store-credit wallet. Off until
 * customers and wallets arrive in Stage 6; a wallet payout uploaded while it
 * is off is kept and flagged. The till reads it from GET /api/v1/device.
 */
final class RefundToWallet
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
