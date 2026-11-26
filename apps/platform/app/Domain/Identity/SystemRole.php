<?php

namespace App\Domain\Identity;

/**
 * The built-in roles every business starts with (EMP-01). Owners can edit
 * the permissions and limits of every role except Owner, and add custom
 * roles (EMP-02).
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
            self::Manager => self::allExcept(Permission::ManageBilling, Permission::ManageSettings),
            self::Cashier => [Permission::Sell, Permission::ApplyDiscount],
            self::StockClerk => [Permission::CountStock, Permission::ReceiveStock],
            self::Accountant => [Permission::AccessBackOffice, Permission::ViewReports, Permission::ViewCostPrices],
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
