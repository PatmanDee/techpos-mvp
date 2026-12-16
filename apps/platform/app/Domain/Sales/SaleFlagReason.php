<?php

namespace App\Domain\Sales;

/**
 * Why an uploaded sale was flagged for review (LPV-07, ADR 0012). The sale
 * is stored regardless: a completed sale is never refused.
 */
enum SaleFlagReason: string
{
    /** The sale arrived without any lines. */
    case NoLines = 'no_lines';

    /** Line or sale totals differ from the money kernel's result. */
    case TotalsMismatch = 'totals_mismatch';

    /** A tender or change part was converted at an amount its stored rate does not give. */
    case ConversionMismatch = 'conversion_mismatch';

    /** A currency carries two different rates, or the base currency a rate other than 1. */
    case RatesInconsistent = 'rates_inconsistent';

    /** Tenders minus change do not equal the total plus rounding. */
    case Unbalanced = 'unbalanced';

    /** The sale uses a currency the business has not enabled. */
    case CurrencyNotEnabled = 'currency_not_enabled';

    /** The cashier named by the device is not a member of the business. */
    case UnknownCashier = 'unknown_cashier';

    /** Another sale of the business already has this receipt number. */
    case DuplicateReceiptNumber = 'duplicate_receipt_number';

    /** The device made the sale after the business's licence was suspended (ADR 0016). */
    case LicenceSuspended = 'licence_suspended';

    /**
     * A price override, a discount above the cashier's limit or a price
     * level the cashier may not choose, with no approver who may approve it
     * (ADR 0025).
     */
    case ApprovalMissing = 'approval_missing';

    /**
     * An electronic tender has no reference (transaction ID, slip or
     * transfer reference) although its method needs one (PAY-10).
     */
    case ReferenceMissing = 'reference_missing';

    /**
     * POS-09, ADR 0027: the owner blocks sales below zero, and this sale
     * took an item below zero (another till sold it first, or the till's
     * levels were out of date). The sale stands.
     */
    case StockBelowZero = 'stock_below_zero';

    /**
     * RET-04, ADR 0026 part 9: an exchange credit names a refund the server
     * does not have yet. When it arrives the sale is checked again.
     */
    case ExchangeUnmatched = 'exchange_unmatched';

    /** The refund behind an exchange credit arrived later and was checked against it. */
    case ExchangeMatched = 'exchange_matched';

    /**
     * An exchange credit names no refund, or its refund does not pay this
     * sale the same amount in the same currency.
     */
    case ExchangeMismatch = 'exchange_mismatch';

    /** An earlier sale already spent the credit of the refund this one names. */
    case ExchangeReused = 'exchange_reused';

    /**
     * ADR 0030: the sale pays an open ticket another till (or this one,
     * offline) had already paid or deleted. The sale stands.
     */
    case TicketClosed = 'ticket_closed';

    /**
     * POS-07, ADR 0031: the sale names a customer the server does not have
     * (the till's upload of them was refused, or is still to come). The
     * sale stands; it is linked once the customer arrives.
     */
    case CustomerMissing = 'customer_missing';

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
     * CRD-02, ADR 0033: the sale took the balance over the limit with no
     * approval from someone who may allow it (often two tills offline).
     */
    case AccountOverLimit = 'account_over_limit';

    /** PAY-07, ADR 0033: the cashier may not sell on account. Kept and charged. */
    case AccountNotAllowed = 'account_not_allowed';

    /** ADR 0034: shifts are on but the sale names no shift. Kept; its cash counts in no cash-up. */
    case NoShift = 'no_shift';

    /** ADR 0025 slice 19: sent from a till after it was retired, by someone who signed in to do it. */
    case DeviceRetired = 'device_retired';
}
