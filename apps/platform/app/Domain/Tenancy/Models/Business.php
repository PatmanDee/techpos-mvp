<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Money\PricingMode;
use App\Domain\Money\RoundingDirection;
use App\Domain\Stock\NegativeStock;
use App\Domain\Tenancy\BusinessType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The tenant (ADR 0003). Not scoped by the Eloquent business scope:
 * row-level security limits it to the current business or a member's own
 * businesses.
 *
 * @property string $id
 * @property string $name
 * @property string|null $trading_name
 * @property string|null $address
 * @property BusinessType $business_type
 * @property bool $vat_registered
 * @property string|null $tin
 * @property string|null $vat_number
 * @property string $base_currency
 * @property PricingMode $pricing_mode
 * @property bool $prices_include_tax
 * @property RoundingDirection $change_rounding
 * @property string $plan
 * @property bool $shares_barcodes Suggest GS1 barcodes to the shared catalogue (ADR 0023)
 * @property NegativeStock $negative_stock POS-09: allow, warn or block a sale below zero (ADR 0027)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 */
class Business extends Model
{
    use HasUuids;

    protected $fillable = [
        'id', 'name', 'trading_name', 'address', 'business_type', 'vat_registered', 'tin',
        'vat_number', 'base_currency', 'pricing_mode', 'prices_include_tax', 'change_rounding', 'plan',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'business_type' => BusinessType::class,
            'vat_registered' => 'boolean',
            'prices_include_tax' => 'boolean',
            'shares_barcodes' => 'boolean',
            'change_rounding' => RoundingDirection::class,
            'pricing_mode' => PricingMode::class,
            'negative_stock' => NegativeStock::class,
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Store, $this>
     */
    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    /**
     * @return HasMany<BusinessCurrency, $this>
     */
    public function currencies(): HasMany
    {
        return $this->hasMany(BusinessCurrency::class);
    }
}
