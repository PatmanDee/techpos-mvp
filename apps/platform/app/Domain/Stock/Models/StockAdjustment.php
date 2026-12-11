<?php

namespace App\Domain\Stock\Models;

use App\Domain\Stock\AdjustmentReason;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock adjustment (INV-03, ADR 0027): stock written off, found or
 * counted, with a reason. Append-only; its lines move the ledger.
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string|null $device_id
 * @property string|null $membership_id
 * @property string|null $approved_by_membership_id
 * @property AdjustmentReason $reason
 * @property string|null $note
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 * @property-read Collection<int, StockAdjustmentLine> $lines
 */
class StockAdjustment extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['store_id', 'device_id', 'membership_id', 'approved_by_membership_id', 'reason', 'note', 'occurred_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => AdjustmentReason::class,
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<StockAdjustmentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockAdjustmentLine::class, 'adjustment_id')->orderBy('position');
    }
}
