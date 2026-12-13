<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The result for one counted item (CNT-05, CNT-06, ADR 0029), written once
 * when the count is posted: what the ledger held when the item was counted,
 * what was counted, the difference and its value at the item's cost. The
 * difference is the item's count_correction movement. Append-only.
 *
 * @property string $id
 * @property string $business_id
 * @property string $count_id
 * @property string $variant_id
 * @property int $round
 * @property Carbon $counted_at
 * @property string $expected Base units, 3 places
 * @property string $counted
 * @property string $variance
 * @property int|null $unit_cost_minor
 * @property int|null $variance_value_minor
 * @property Carbon $created_at
 */
class StockCountLine extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['count_id', 'variant_id', 'round', 'counted_at', 'expected', 'counted', 'variance', 'unit_cost_minor', 'variance_value_minor'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'counted_at' => 'datetime',
            'expected' => 'decimal:3',
            'counted' => 'decimal:3',
            'variance' => 'decimal:3',
            'unit_cost_minor' => 'integer',
            'variance_value_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
