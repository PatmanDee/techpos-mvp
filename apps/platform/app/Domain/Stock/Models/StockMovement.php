<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One change to a variant's stock in a shop (spec 6.6, ADR 0004, ADR 0026).
 * Stock on hand is the sum of movements. Written only by the server, through
 * StockLedger::move(), which keeps stock_levels in step (ADR 0027).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $variant_id
 * @property string $quantity Base units, signed, 3 places
 * @property string $reason sale | refund | void, or an adjustment's reason code
 * @property string $source_type sale | refund | void | adjustment
 * @property string $source_id
 * @property string $source_line_id
 * @property string|null $membership_id Who moved it; null on slice 1 rows
 * @property int|null $unit_cost_minor Base currency, at the time; null when not known
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
class StockMovement extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['store_id', 'variant_id', 'quantity', 'reason', 'source_type', 'source_id', 'source_line_id', 'occurred_at', 'membership_id', 'unit_cost_minor'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost_minor' => 'integer',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
