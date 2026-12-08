<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One change to a variant's price or cost (PRD-10), with who made it.
 * Append-only (ADR 0004); a database trigger enforces it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $variant_id
 * @property string $kind
 * @property string|null $pack_id Null: the single unit.
 * @property string|null $store_id Null: the business price; else the shop's own (LOC-01).
 * @property string|null $price_level_id
 * @property string $currency
 * @property int|null $old_minor
 * @property int|null $new_minor
 * @property string|null $changed_by_user_id
 * @property CarbonImmutable $created_at
 */
class PriceChange extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    public const string PRICE = 'price';

    public const string COST = 'cost';

    protected $fillable = ['variant_id', 'pack_id', 'kind', 'price_level_id', 'currency', 'old_minor', 'new_minor', 'changed_by_user_id', 'store_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_minor' => 'integer',
            'new_minor' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
