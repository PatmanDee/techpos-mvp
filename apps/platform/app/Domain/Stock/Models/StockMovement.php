<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One change to a variant's stock in a shop (spec 6.6, ADR 0004, ADR 0026).
 * Stock on hand is the sum of movements. Written only by the server.
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $variant_id
 * @property string $quantity Base units, signed, 3 places
 * @property string $reason sale | refund | void
 * @property string $source_type sale | refund | void
 * @property string $source_id
 * @property string $source_line_id
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
class StockMovement extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['store_id', 'variant_id', 'quantity', 'reason', 'source_type', 'source_id', 'source_line_id', 'occurred_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
