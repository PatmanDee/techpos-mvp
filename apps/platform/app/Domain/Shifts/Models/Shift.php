<?php

namespace App\Domain\Shifts\Models;

use App\Domain\Devices\Models\Device;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Tenancy\Models\Store;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A till's drawer from opening to closing (SHF-01, ADR 0034). Written once
 * by the till; it closes with a count of kind close or office_close.
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $device_id
 * @property string|null $opened_by_membership_id
 * @property Carbon $device_created_at
 * @property Carbon $server_received_at
 * @property-read Device|null $device
 * @property-read Store|null $store
 */
class Shift extends Model
{
    use AppendOnly, BelongsToBusiness;

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'device_created_at' => 'datetime',
            'server_received_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return HasMany<ShiftCount, $this>
     */
    public function counts(): HasMany
    {
        return $this->hasMany(ShiftCount::class);
    }
}
