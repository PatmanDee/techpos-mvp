<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0035, ADR 0025 slice 18: expenses paid from the till (SHF-03,
 * EXP-01): "Expense" with its category, and "Stock bought", as reasons for
 * a pay-out. It shows inside the shift screen, so it needs TillShifts too.
 * Off until the till slice has been checked on the emulator and the tablet.
 * The till reads it from GET /api/v1/device; the server records expenses
 * whether or not it is on.
 */
final class TillExpenses
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
