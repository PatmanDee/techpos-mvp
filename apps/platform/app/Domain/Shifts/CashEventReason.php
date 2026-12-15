<?php

namespace App\Domain\Shifts;

/**
 * Why cash was paid in or out (SHF-02, ADR 0034). "Other" needs a note.
 * An expense (SHF-03, ADR 0035) carries its category; the server makes the
 * linked expense. Stock bought with till cash has its own reason, because it
 * counts as cost of goods when sold.
 */
enum CashEventReason: string
{
    case PettyCash = 'petty_cash';
    case OwnerWithdrawal = 'owner_withdrawal';
    case BankDeposit = 'bank_deposit';
    case FloatTopUp = 'float_top_up';
    case Expense = 'expense';
    case StockPurchase = 'stock_purchase';
    case Other = 'other';

    /**
     * Whether the office may record an older pay-out with this reason as an
     * expense (ADR 0035): never the owner's money, the bank's or stock.
     * "Expense" itself is here for one the server could not make, for
     * example for want of a rate.
     */
    public function mayBeExpense(): bool
    {
        return in_array($this, [self::PettyCash, self::Other, self::Expense], true);
    }
}
