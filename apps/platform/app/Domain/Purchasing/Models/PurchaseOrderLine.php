<?php

namespace App\Domain\Purchasing\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One item of an order to a supplier (SUP-09, SUP-02, ADR 0028 part 10):
 * how many of which pack, the supplier's code, and the shop's level and
 * low-stock level when it was sent. Append-only.
 *
 * @property string $id
 * @property string $business_id
 * @property string $order_id
 * @property int $position
 * @property string $variant_id
 * @property string|null $pack_id
 * @property string $pack_factor Decimal string, 3 places
 * @property string $quantity Purchase units
 * @property string $base_quantity Base units
 * @property string|null $supplier_code
 * @property string $level Base units, 3 places
 * @property string|null $low_stock_at Base units, 3 places
 * @property Carbon $created_at
 */
class PurchaseOrderLine extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'position', 'variant_id', 'pack_id', 'pack_factor', 'quantity', 'base_quantity',
        'supplier_code', 'level', 'low_stock_at',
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
            'level' => 'decimal:3',
            'low_stock_at' => 'decimal:3',
            'created_at' => 'datetime',
        ];
    }
}
