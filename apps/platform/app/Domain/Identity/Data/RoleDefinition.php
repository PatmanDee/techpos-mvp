<?php

namespace App\Domain\Identity\Data;

use App\Domain\Identity\Permission;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A custom role as the owner defines it (EMP-02, EMP-05): a name, a set of
 * permissions and its limits. The refund limit is in the base currency;
 * null means no limit.
 */
final readonly class RoleDefinition
{
    /** @var list<Permission> In the order of the Permission enum. */
    public array $permissions;

    public string $maxDiscountPercent;

    /**
     * @param  list<Permission>  $permissions
     */
    public function __construct(
        public string $name,
        array $permissions,
        string $maxDiscountPercent,
        public ?Money $refundLimit,
    ) {
        $this->permissions = array_values(array_filter(
            Permission::cases(),
            fn (Permission $permission): bool => in_array($permission, $permissions, true),
        ));

        foreach ($this->permissions as $permission) {
            if (in_array($permission, Permission::ownerOnly(), true)) {
                throw new InvalidArgumentException("[{$permission->value}] belongs to the owner role only.");
            }
        }

        $percent = BigDecimal::of($maxDiscountPercent);

        if ($percent->isNegative() || $percent->isGreaterThan(100)) {
            throw new InvalidArgumentException('A maximum discount is between 0 and 100 percent.');
        }

        $this->maxDiscountPercent = (string) $percent->strippedOfTrailingZeros();

        if ($refundLimit !== null && $refundLimit->isNegative()) {
            throw new InvalidArgumentException('A refund limit cannot be negative.');
        }
    }

    /**
     * @return list<string>
     */
    public function permissionValues(): array
    {
        return array_map(fn (Permission $permission): string => $permission->value, $this->permissions);
    }

    /**
     * @return array{max_discount_percent: string, refund_limit_minor: int|null}
     */
    public function limits(): array
    {
        return [
            'max_discount_percent' => $this->maxDiscountPercent,
            'refund_limit_minor' => $this->refundLimit?->getMinorAmount()->toInt(),
        ];
    }
}
