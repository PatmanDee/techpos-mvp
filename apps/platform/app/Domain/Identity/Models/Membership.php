<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Permission;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Tenancy\BusinessScope;
use App\Domain\Tenancy\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person's access to one business: their role and their PIN (ADR 0003,
 * ADR 0005). One person may hold memberships in many businesses.
 *
 * @property string $id
 * @property string $business_id
 * @property string $user_id
 * @property string $role_id
 * @property string|null $pin_lookup
 * @property string|null $pin_hash
 * @property string|null $display_name
 * @property Carbon|null $pin_set_at
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $last_seen_at
 * @property-read Business $business
 * @property-read User $user
 * @property-read Role $role
 */
class Membership extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['user_id', 'role_id'];

    protected $hidden = ['pin_lookup', 'pin_hash'];

    /**
     * The till shows this name (ADR 0025), because the users table never
     * goes to a device (ADR 0012). Copied from the person's name on joining.
     */
    protected static function booted(): void
    {
        static::creating(function (self $membership): void {
            $name = User::query()->whereKey($membership->user_id)->value('name');
            $membership->display_name ??= is_string($name) ? $name : null;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pin_set_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * A person's own memberships across all their businesses, e.g. for the
     * business switcher. The one sanctioned bypass of the business scope:
     * row-level security still limits the rows to the current user, so the
     * tenant context must have that user set.
     *
     * @return Builder<self>
     */
    public static function ownedByUserAcrossBusinesses(User $user): Builder
    {
        return self::query()->withoutGlobalScope(BusinessScope::class)->where('user_id', $user->id);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    public function can(Permission $permission): bool
    {
        return $this->isActive() && $this->role->grants($permission);
    }
}
