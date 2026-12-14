<?php

namespace App\Domain\Credit;

/**
 * What an account entry is (CRD-01 to CRD-03, CRD-07, ADR 0033). Charges
 * add to what the customer owes; the rest take away, except an adjustment,
 * which may do either.
 */
enum AccountEntryKind: string
{
    /** PAY-07: a sale paid on account. */
    case SaleCharge = 'sale_charge';

    /** CRD-03: a payment against the account. */
    case Payment = 'payment';

    /** CRD-03: a refund of a sale on account, back onto the account. */
    case RefundCredit = 'refund_credit';

    /** RET-06: a voided sale on account, undone exactly. */
    case VoidReversal = 'void_reversal';

    /** CRD-07, MIG-07: what the paper credit book said was owed. */
    case OpeningBalance = 'opening_balance';

    /** A correction in the back office, with a note. */
    case Adjustment = 'adjustment';

    /**
     * Whether the entry is a charge that falls due after the terms.
     */
    public function isCharge(): bool
    {
        return $this === self::SaleCharge || $this === self::OpeningBalance;
    }
}
