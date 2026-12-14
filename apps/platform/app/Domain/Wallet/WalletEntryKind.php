<?php

namespace App\Domain\Wallet;

/**
 * Why a wallet entry was written (ADR 0032). Expiry (WAL-06, P2) will be
 * one more kind.
 */
enum WalletEntryKind: string
{
    /** WAL-02: change the shop could not give in cash. */
    case ChangeCredit = 'change_credit';

    /** WAL-03: a refund paid back to the wallet. */
    case RefundCredit = 'refund_credit';

    /** PAY-08: a sale paid from the wallet. */
    case TenderDebit = 'tender_debit';

    /** RET-06: a void undoing its sale's wallet tenders and change. */
    case VoidReversal = 'void_reversal';

    /** A correction or credit made in the back office, with a note. */
    case Adjustment = 'adjustment';
}
