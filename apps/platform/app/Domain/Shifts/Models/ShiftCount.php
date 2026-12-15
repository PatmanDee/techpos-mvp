<?php

namespace App\Domain\Shifts\Models;

use App\Domain\Shifts\CountKind;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A float, mid-shift or closing count (SHF-01, SHF-04, SHF-05, ADR 0034),
 * or a close from the back office.
 *
 * @property string $id
 * @property string $business_id
 * @property string $shift_id
 * @property CountKind $kind
 * @property string|null $store_id
 * @property string|null $device_id
 * @property string|null $membership_id
 * @property string|null $approved_by_membership_id
 * @property string|null $reason
 * @property array<string, int>|null $expected
 * @property Carbon $device_created_at
 * @property Carbon $server_received_at
 */
class ShiftCount extends Model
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
            'kind' => CountKind::class,
            'expected' => 'array',
            'device_created_at' => 'datetime',
            'server_received_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ShiftCountLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ShiftCountLine::class, 'count_id');
    }
}
