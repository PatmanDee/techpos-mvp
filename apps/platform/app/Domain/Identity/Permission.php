<?php

namespace App\Domain\Identity;

/**
 * Granular permissions (EMP-02, EMP-05). Roles are sets of these; custom
 * roles pick any subset. Enforced on the server and on the device.
 */
enum Permission: string
{
    // Selling (POS)
    case Sell = 'sales.sell';
    case ApplyDiscount = 'sales.discount';
    case OverridePrice = 'sales.price_override';
    case ChangePriceLevel = 'sales.price_level';
    case VoidSale = 'sales.void';
    case Refund = 'sales.refund';
    case OpenDrawerNoSale = 'drawer.no_sale';
    case ApproveOverrides = 'approvals.give';
    /** PAY-07, CRD-01, ADR 0033: put a sale on a customer's account, within their limit. */
    case SellOnAccount = 'credit.sell';
    /** CRD-02, ADR 0033: let a sale on account go over the customer's limit, with a PIN. */
    case OverrideCreditLimit = 'credit.override';
    /** SHF-01, SHF-04, SHF-05, ADR 0034: open a shift, count, drop cash to the safe and close. */
    case RunShifts = 'shifts.run';
    /** SHF-02, ADR 0034: pay cash into or out of the drawer, with a reason. */
    case PayCashInOut = 'cash.pay_in_out';
    /** SHF-05, ADR 0034: see the expected cash before submitting a count (the count is blind otherwise). */
    case SeeExpectedCash = 'shifts.see_expected';

    // Stock
    case CountStock = 'stock.count';
    case ReceiveStock = 'stock.receive';
    case AdjustStock = 'stock.adjust';
    case ViewCostPrices = 'costs.view';

    // Back office
    case AccessBackOffice = 'backoffice.access';
    case ViewReports = 'reports.view';
    case ManageCatalogue = 'catalogue.manage';
    case ManageRates = 'rates.manage';
    case ManagePayments = 'payments.manage';
    case ManageCustomers = 'customers.manage';
    /** CUS-05, ADR 0031: erase a customer's personal details on request. Owner only. */
    case EraseCustomers = 'customers.erase';
    /** ADR 0032: credit or debit a customer's store credit, with a note. */
    case AdjustWallets = 'wallets.adjust';
    /** CRD-01, CRD-03, CRD-07, ADR 0033: credit terms, payments, adjustments and opening balances. */
    case ManageCredit = 'credit.manage';
    /** EXP-01, ADR 0035: record and reverse expenses in the back office. */
    case ManageExpenses = 'expenses.manage';
    /** PAY-11, ADR 0036: see electronic payments, accept them, mark them not received, and undo that. */
    case ReconcilePayments = 'payments.reconcile';
    case ManageEmployees = 'employees.manage';
    case ManageDevices = 'devices.manage';
    case ManageSettings = 'settings.manage';
    case ManageBilling = 'billing.manage';
    case ViewActivity = 'activity.view';

    /**
     * Where the permission is used: at the till, in stock work or in the
     * back office. The back office groups the permission matrix by it.
     */
    public function group(): string
    {
        return match ($this) {
            self::Sell, self::ApplyDiscount, self::OverridePrice, self::ChangePriceLevel,
            self::VoidSale, self::Refund, self::OpenDrawerNoSale, self::ApproveOverrides,
            self::SellOnAccount, self::OverrideCreditLimit,
            self::RunShifts, self::PayCashInOut, self::SeeExpectedCash => 'selling',
            self::CountStock, self::ReceiveStock, self::AdjustStock, self::ViewCostPrices => 'stock',
            default => 'back_office',
        };
    }

    /**
     * Permissions only the owner role may hold.
     *
     * @return list<self>
     */
    public static function ownerOnly(): array
    {
        return [self::ManageBilling, self::EraseCustomers];
    }
}
