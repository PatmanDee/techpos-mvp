<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A set of permissions and limits within one business (EMP-01, EMP-02, EMP-05).
 *
 * @property string $id
 * @property string $business_id
 * @property SystemRole|null $key
 * @property string $name
 * @property list<string> $permissions
 * @property array{max_discount_percent: string, refund_limit_minor: int|null} $limits
 * @property Carbon|null $archived_at
 */
class Role extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['key', 'name', 'permissions', 'limits'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'key' => SystemRole::class,
            'permissions' => 'array',
            'limits' => 'array',
            'archived_at' => 'datetime',
        ];
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission->value, $this->permissions, true);
    }

    /**
     * The active roles a person may give to staff: Owner only when they
     * are an owner themselves (ADR 0010).
     *
     * @return Builder<self>
     */
    public static function assignableBy(Membership $actor): Builder
    {
        $query = self::query()->whereNull('archived_at');

        if (! $actor->role->isOwner()) {
            $query->where(fn (Builder $roles) => $roles->whereNull('key')->orWhere('key', '!=', SystemRole::Owner->value));
        }

        return $query;
    }

    /**
     * Roles as the back office lists them: system roles in their usual
     * order, then custom roles by name.
     *
     * @param  iterable<self>  $roles
     * @return list<self>
     */
    public static function inDisplayOrder(iterable $roles): array
    {
        $list = [...$roles];
        $order = array_flip(array_map(fn (SystemRole $role): string => $role->value, SystemRole::cases()));

        usort($list, fn (self $a, self $b): int => [$a->key === null ? 1 : 0, $a->key === null ? 0 : $order[$a->key->value], $a->name]
            <=> [$b->key === null ? 1 : 0, $b->key === null ? 0 : $order[$b->key->value], $b->name]);

        return $list;
    }

    public function isOwner(): bool
    {
        return $this->key === SystemRole::Owner;
    }
}
