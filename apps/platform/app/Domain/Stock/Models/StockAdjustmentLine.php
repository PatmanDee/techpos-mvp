<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One item of a stock adjustment (ADR 0027): the change in base units, the
 * count it was set to if any, and the unit cost at the time.
 *
 * @property string $id
 * @property string $business_id
 * @property string $adjustment_id
 * @property int $position
 * @property string $variant_id
 * @property string $quantity Base units, signed, 3 places
 * @property string|null $counted_quantity
 * @property int|null $unit_cost_minor
 * @property Carbon $created_at
 */
class StockAdjustmentLine extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['adjustment_id', 'position', 'variant_id', 'quantity', 'counted_quantity', 'unit_cost_minor'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'decimal:3',
            'counted_quantity' => 'decimal:3',
            'unit_cost_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
