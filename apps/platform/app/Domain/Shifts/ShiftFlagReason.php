<?php

namespace App\Domain\Shifts;

/**
 * What the server found wrong with a till's shift, count or cash event
 * (ADR 0034, ADR 0006). The row is kept as the till sent it.
 */
enum ShiftFlagReason: string
{
    /** A second shift opened on a till whose earlier shift was still open. */
    case ShiftOverlap = 'shift_overlap';
    /** A count or cash event whose shift has not arrived. */
    case ShiftMissing = 'shift_missing';
    /** A close for a shift already closed (by the till or the office). */
    case AlreadyClosed = 'already_closed';
    /** SHF-07: a variance over the threshold without a valid approver and a reason. */
    case VarianceUnapproved = 'variance_unapproved';
    /** The expected cash the till showed differs from the server's. */
    case ExpectedDiffers = 'expected_differs';
    /** A pay-in, pay-out, drop or no-sale by someone whose role does not allow it. */
    case CashNotAllowed = 'cash_not_allowed';

    // SHF-03, ADR 0035: an expense paid at a till.

    /** No category, or one this server does not know: kept as "other". */
    case ExpenseCategoryMissing = 'expense_category_missing';
    /** No usable rate from the till: today's was used, or no expense was made when there is none. */
    case ExpenseRateMissing = 'expense_rate_missing';

    // CRD-03, ADR 0034 slice 4c: a payment on account taken on a till,
    // kept and flagged, never refused.

    /** The customer is not on the server (refused or not sent yet). */
    case AccountCustomerMissing = 'account_customer_missing';
    /** The customer's details were erased; the payment still counts. */
    case AccountCustomerErased = 'account_customer_erased';
    /** Credit is not turned on for the customer; the payment still counts. */
    case AccountNotEnabled = 'account_not_enabled';
    /** The till converted into another currency than the account's: nothing posted. */
    case AccountCurrencyMismatch = 'account_currency_mismatch';
    /** Taken by someone without credit.sell; the payment still counts. */
    case AccountPaymentNotAllowed = 'account_payment_not_allowed';
}
