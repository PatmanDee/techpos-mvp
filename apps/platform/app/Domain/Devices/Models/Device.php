<?php

namespace App\Domain\Devices\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Tenancy\Models\Store;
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

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function receiptPrefix(): string
    {
        return $this->store->code.'-'.$this->code;
    }
}
