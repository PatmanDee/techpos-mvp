<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0032, ADR 0025 slice 15: store credit on the till (WAL-01 to WAL-04):
 * paying from the wallet, putting change on it, the balance on the
 * customer sheet and the receipt, and sending it by WhatsApp. Off until the
 * till slice has been checked on the emulator and the tablet. The till
 * reads it from GET /api/v1/device. The server writes wallet entries
 * whether or not it is on, since a till may have used the wallet before it
 * was turned off. Refunds to the wallet have their own flag, RefundToWallet.
 */
final class TillWallet
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
