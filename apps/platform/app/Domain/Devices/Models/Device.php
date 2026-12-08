<?php

namespace App\Domain\Devices\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * A registered POS device (DEV-01 to DEV-03). It authenticates with its own
 * token; the person using it is identified by PIN. Its receipt prefix is
 * the store code plus its own code, so it is unique even when several
 * devices share a counter (ADR 0010).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string|null $counter_id
 * @property string $code
 * @property string $name
 * @property string $platform
 * @property string $app_version
 * @property string $status
 * @property string $registered_by_user_id
 * @property Carbon|null $last_sync_at
 * @property Carbon|null $deactivated_at
 * @property string|null $deactivated_by_user_id
 * @property-read Store $store
 */
class Device extends Model
{
    use BelongsToBusiness, HasApiTokens, HasUuids;

    public const string ACTIVE = 'active';

    public const string DEACTIVATED = 'deactivated';

    /**
     * A till silent this long needs a look (ADR 0024: the devices summary,
     * the sidebar badge and the bell all use this rule).
     */
    public const int STALE_HOURS = 24;

    protected $fillable = ['store_id', 'counter_id', 'code', 'name', 'platform', 'app_version', 'registered_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_sync_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Active devices that have not synced for a day; one that never synced
     * counts a day after it was registered, not straight away.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notSynced(Builder $query): void
    {
        $cutoff = now()->subHours(self::STALE_HOURS);

        $query->where('status', self::ACTIVE)
            ->where(fn (Builder $inner) => $inner
                ->where('last_sync_at', '<', $cutoff)
                ->orWhere(fn (Builder $never) => $never->whereNull('last_sync_at')->where('created_at', '<', $cutoff)));
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function receiptPrefix(): string
    {
        return $this->store->code.'-'.$this->code;
    }
}
