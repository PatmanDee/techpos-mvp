<?php

namespace App\Domain\Identity;

/**
 * The built-in roles every business starts with (EMP-01). They never
 * change; owners add custom roles for anything different (EMP-02,
 * ADR 0014).
 */
enum SystemRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Cashier = 'cashier';
    case StockClerk = 'stock_clerk';
    case Accountant = 'accountant';

    public function label(): string
    {
        return match ($this) {
            self::Owner => __('Owner'),
            self::Manager => __('Manager'),
            self::Cashier => __('Cashier'),
            self::StockClerk => __('Stock clerk'),
            self::Accountant => __('Accountant'),
        };
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            // The activity record is the owner's to share (ADR 0024): a manager
            // sees it only through a role the owner gives "View activity".
            // Erasing a customer cannot be undone (CUS-05, ADR 0031): owners only.
            // SHF-05, ADR 0034: the count stays blind for managers unless the owner gives "See expected cash".
            self::Manager => self::allExcept(Permission::ManageBilling, Permission::ManageSettings, Permission::ManagePayments, Permission::ViewActivity, Permission::EraseCustomers, Permission::SeeExpectedCash),
            // CRD-01, ADR 0033: cashiers sell on account within the limit. ADR 0034: and run their shift.
            self::Cashier => [Permission::Sell, Permission::ApplyDiscount, Permission::SellOnAccount, Permission::RunShifts],
            self::StockClerk => [Permission::CountStock, Permission::ReceiveStock],
            self::Accountant => [Permission::AccessBackOffice, Permission::ViewReports, Permission::ViewCostPrices, Permission::ReconcilePayments],
        };
    }

    /**
     * @return list<Permission>
     */
    private static function allExcept(Permission ...$excluded): array
    {
        $permissions = [];

        foreach (Permission::cases() as $permission) {
            if (! in_array($permission, $excluded, true)) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }

    /**
     * EMP-05 limits. refund_limit_minor is in the base currency; null means
     * no limit.
     *
     * @return array{max_discount_percent: string, refund_limit_minor: int|null}
     */
    public function limits(): array
    {
        return match ($this) {
            self::Owner, self::Manager => ['max_discount_percent' => '100', 'refund_limit_minor' => null],
            self::Cashier => ['max_discount_percent' => '5', 'refund_limit_minor' => 0],
            self::StockClerk, self::Accountant => ['max_discount_percent' => '0', 'refund_limit_minor' => 0],
        };
    }
}
