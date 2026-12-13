<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An item to count in a stock count (ADR 0029), fixed when the count
 * starts, or added when someone counts an item outside the scope. A recount
 * (CNT-07) starts the item's next round; only the latest round counts.
 *
 * @property string $id
 * @property string $business_id
 * @property string $count_id
 * @property string $variant_id
 * @property int $round
 * @property bool $added_during_count
 * @property Carbon|null $recount_requested_at
 * @property string|null $recount_requested_by_membership_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class StockCountItem extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['count_id', 'variant_id', 'round', 'added_during_count'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'added_during_count' => 'boolean',
            'recount_requested_at' => 'datetime',
        ];
    }
}
