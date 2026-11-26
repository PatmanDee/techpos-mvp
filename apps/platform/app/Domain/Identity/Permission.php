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

    // Stock
    case CountStock = 'stock.count';
    case ReceiveStock = 'stock.receive';
    case AdjustStock = 'stock.adjust';
    case ViewCostPrices = 'costs.view';

    // Back office
    case AccessBackOffice = 'backoffice.access';
    case ViewReports = 'reports.view';
    case ManageCatalogue = 'catalogue.manage';
    case ManageCustomers = 'customers.manage';
    case ManageEmployees = 'employees.manage';
    case ManageDevices = 'devices.manage';
    case ManageSettings = 'settings.manage';
    case ManageBilling = 'billing.manage';

    /**
     * Permissions only the owner role may hold.
     *
     * @return list<self>
     */
    public static function ownerOnly(): array
    {
        return [self::ManageBilling];
    }
}
