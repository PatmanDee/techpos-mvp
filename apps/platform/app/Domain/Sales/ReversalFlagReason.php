<?php

namespace App\Domain\Sales;

/**
 * Why an uploaded refund or void was flagged for review (LPV-07, ADR 0026).
 * It is stored regardless: like a sale, it already happened in the shop.
 */
enum ReversalFlagReason: string
{
    /** The original sale has not reached the server yet. */
    case OriginalMissing = 'original_missing';

    /** The original sale arrived later and the refund or void was checked against it. */
    case OriginalArrived = 'original_arrived';

    /** The refund's currency or rate is not the sale's. */
    case NotTheSaleTerms = 'not_the_sale_terms';

    /** Line or refund totals differ from what the money kernel gives. */
    case TotalsMismatch = 'totals_mismatch';

    /** More of a line was refunded than was sold, counting every refund so far. */
    case OverRefunded = 'over_refunded';

    /** A payout was converted at an amount its rate does not give, or at a rate other than the sale's. */
    case ConversionMismatch = 'conversion_mismatch';

    /** Payouts converted plus rounding do not equal what the refund owed. */
    case Unbalanced = 'unbalanced';

    /** The refund was above the cashier's limit, or a void had no approver who may approve it (RET-06). */
    case ApprovalMissing = 'approval_missing';

    /** An electronic payout has no reference although its method needs one (PAY-10). */
    case ReferenceMissing = 'reference_missing';

    /** A payout to store credit while refunds to the wallet are off. */
    case WalletNotEnabled = 'wallet_not_enabled';

    /** The cashier named by the device is not a member of the business. */
    case UnknownCashier = 'unknown_cashier';

    /** The sale was already voided by an earlier void. */
    case AlreadyVoided = 'already_voided';

    /** A refund of a sale that has been voided. */
    case RefundOfVoidedSale = 'refund_of_voided_sale';

    /** A void of a sale that already had a refund. */
    case VoidAfterRefund = 'void_after_refund';

    /** A void on another till, or on a later day than the sale (ADR 0026). */
    case VoidOutsideWindow = 'void_outside_window';
}
