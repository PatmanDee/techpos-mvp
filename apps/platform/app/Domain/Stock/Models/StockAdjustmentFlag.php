<?php

namespace App\Domain\Stock\Models;

use App\Domain\Stock\AdjustmentFlagReason;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the server found about an adjustment a till uploaded (ADR 0027
 * part 8, ADR 0006). The adjustment is kept as made; the flag is for the
 * owner. Append-only.
 *
 * @property string $id
 * @property string $business_id
 * @property string $adjustment_id
 * @property AdjustmentFlagReason $reason
 * @property array<string, mixed> $details
 * @property Carbon $created_at
 */
class StockAdjustmentFlag extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['adjustment_id', 'reason', 'details'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => AdjustmentFlagReason::class,
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
