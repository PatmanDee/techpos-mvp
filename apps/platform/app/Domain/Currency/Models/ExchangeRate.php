<?php

namespace App\Domain\Currency\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One exchange rate set by the shop (CUR-02, ADR 0018): units of the
 * currency per 1 base unit, in force from `effective_at`. Without a shop it
 * is the business's rate; with one it overrides it for that shop, and a
 * shop row without a rate hands the shop back to the business rate.
 * Append-only (ADR 0004); a database trigger enforces it.
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $store_id
 * @property string $currency
 * @property string|null $rate Decimal string with 6 places, as stored.
 * @property CarbonImmutable $effective_at
 * @property string|null $set_by_user_id
 * @property int $seq Save order, set by the database.
 * @property CarbonImmutable $created_at
 */
class ExchangeRate extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['store_id', 'currency', 'rate', 'effective_at', 'set_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
