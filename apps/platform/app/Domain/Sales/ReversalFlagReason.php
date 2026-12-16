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

    /**
     * RET-04, ADR 0026 part 9: a refund's exchange credit names a new sale
     * the server does not have yet. When it arrives the refund is checked again.
     */
    case ExchangeUnmatched = 'exchange_unmatched';

    /** The new sale of an exchange arrived later and the refund was checked against it. */
    case ExchangeMatched = 'exchange_matched';

    /**
     * A refund's exchange credit names no sale, or the sale does not take it
     * as the same amount in the same currency.
     */
    case ExchangeMismatch = 'exchange_mismatch';

    /** A void of a sale paid with an exchange credit: it is refunded instead (RET-06). */
    case VoidOfExchange = 'void_of_exchange';

    /**
     * WAL-02, WAL-03, ADR 0032: wallet credit or a wallet tender with no
     * customer the server has, so no wallet was credited or debited. Kept;
     * put right with an adjustment.
     */
    case WalletWithoutCustomer = 'wallet_without_customer';

    /**
     * ADR 0032 part 4: the wallet went below zero, usually two tills
     * spending the same credit offline. Kept; the balance shows owed.
     */
    case WalletOverdrawn = 'wallet_overdrawn';

    /** ADR 0032: wallet credit for a customer erased before it synced. */
    case WalletCustomerErased = 'wallet_customer_erased';

    /**
     * WAL-03, ADR 0032 part 3: less went back to the wallet than the wallet
     * paid for the sale (Money\Wallet::refundToWallet).
     */
    case WalletNotReturned = 'wallet_not_returned';

    /** ADR 0033: a sale or refund on account with no customer; nothing was written. */
    case AccountWithoutCustomer = 'account_without_customer';

    /** ADR 0033: on account for a customer whose credit is off; written and flagged. */
    case AccountNotEnabled = 'account_not_enabled';

    /** ADR 0033: on account for a customer erased before it synced. */
    case AccountCustomerErased = 'account_customer_erased';

    /**
     * ADR 0033: on account in another currency than the account's, converted
     * at the stored rates; or not convertible, and not written.
     */
    case AccountCurrencyMismatch = 'account_currency_mismatch';

    /**
     * CRD-03, ADR 0033: the part the account paid did not go back to the
     * account first (Money\CreditBook::refundToAccount).
     */
    case AccountNotReturned = 'account_not_returned';

    /** ADR 0025 slice 19: sent from a till after it was retired, by someone who signed in to do it. */
    case DeviceRetired = 'device_retired';
}
