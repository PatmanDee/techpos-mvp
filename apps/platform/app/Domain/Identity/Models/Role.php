<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\BelongsToBusiness;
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

    public function isOwner(): bool
    {
        return $this->key === SystemRole::Owner;
    }
}
