<?php

namespace App\Domain\Shifts;

/**
 * Why cash was paid in or out (SHF-02, ADR 0034). "Other" needs a note.
 * Expenses (SHF-03, slice 5) will be recorded against a pay-out.
 */
enum CashEventReason: string
{
    case PettyCash = 'petty_cash';
    case OwnerWithdrawal = 'owner_withdrawal';
    case BankDeposit = 'bank_deposit';
    case FloatTopUp = 'float_top_up';
    case Other = 'other';
}
