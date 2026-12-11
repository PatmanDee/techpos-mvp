<?php

namespace App\Domain\Purchasing\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One item of goods received (SUP-03, SUP-04, ADR 0028): what was bought,
 * in what pack, at what cost, and the item's cost before and after its
 * weighted average. Every amount is stored and never worked out again.
 *
 * @property string $id
 * @property string $business_id
 * @property string $receipt_id
 * @property int $position
 * @property string $variant_id
 * @property string|null $pack_id
 * @property string $pack_factor Decimal string, 3 places
 * @property string $quantity Purchase units, signed
 * @property string $base_quantity Base units, signed
 * @property int $unit_cost_minor
 * @property int $total_minor
 * @property int $total_base_minor
 * @property int $base_unit_cost_minor
 * @property int|null $cost_before_minor
 * @property int|null $cost_after_minor
 * @property string|null $supplier_code
 * @property string|null $reverses_line_id
 * @property Carbon $created_at
 */
class GoodsReceiptLine extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'receipt_id', 'position', 'variant_id', 'pack_id', 'pack_factor', 'quantity', 'base_quantity',
        'unit_cost_minor', 'total_minor', 'total_base_minor', 'base_unit_cost_minor',
        'cost_before_minor', 'cost_after_minor', 'supplier_code', 'reverses_line_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'pack_factor' => 'decimal:3',
            'quantity' => 'decimal:3',
            'base_quantity' => 'decimal:3',
            'unit_cost_minor' => 'integer',
            'total_minor' => 'integer',
            'total_base_minor' => 'integer',
            'base_unit_cost_minor' => 'integer',
            'cost_before_minor' => 'integer',
            'cost_after_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
