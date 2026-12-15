<?php

namespace App\Domain\Shifts\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the server worked out for one currency when a shift closed (SHF-06,
 * SHF-07, ADR 0034). Written once.
 *
 * @property string $id
 * @property string $business_id
 * @property string $shift_id
 * @property string $count_id
 * @property string $currency
 * @property int $float_minor
 * @property int $expected_minor
 * @property int $counted_minor
 * @property int $variance_minor
 * @property int $threshold_minor
 * @property bool $over_threshold
 * @property Carbon $created_at
 */
class ShiftResult extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['shift_id', 'count_id', 'currency', 'float_minor', 'expected_minor', 'counted_minor', 'variance_minor', 'threshold_minor', 'over_threshold'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'float_minor' => 'integer',
            'expected_minor' => 'integer',
            'counted_minor' => 'integer',
            'variance_minor' => 'integer',
            'threshold_minor' => 'integer',
            'over_threshold' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
