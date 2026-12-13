<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What one person counted of one item, once (CNT-02, CNT-03, ADR 0029): a
 * scan or a typed amount. Entries of the item's round add up, across people
 * and devices. Append-only: a mistake is taken back by another entry.
 *
 * @property string $id
 * @property string $business_id
 * @property string $count_id
 * @property string $variant_id
 * @property int $round
 * @property string $quantity Base units, signed, 3 places
 * @property string|null $membership_id
 * @property string|null $device_id
 * @property string|null $flag
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
class StockCountEntry extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['count_id', 'variant_id', 'round', 'quantity', 'membership_id', 'device_id', 'flag', 'occurred_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'quantity' => 'decimal:3',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
