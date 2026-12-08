<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A variant's current price at one price level in one currency (PRD-01,
 * PRD-09, CUR-04). Every change is in the price history (PriceChange).
 *
 * @property string $id
 * @property string $business_id
 * @property string $variant_id
 * @property string|null $pack_id Null: the single unit.
 * @property string|null $store_id Null: the business price; else the shop's own (LOC-01).
 * @property string $price_level_id
 * @property string $currency
 * @property int $price_minor
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class VariantPrice extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['variant_id', 'pack_id', 'price_level_id', 'currency', 'price_minor', 'store_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['price_minor' => 'integer'];
    }

    public function price(): Money
    {
        return Money::ofMinor($this->price_minor, $this->currency);
    }
}
