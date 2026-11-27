<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What is sold and counted (PRD-02): its own SKU, barcodes, cost and prices.
 * The cost is per unit in the base currency; null means unknown, never zero
 * (ADR 0017).
 *
 * @property string $id
 * @property string $business_id
 * @property string $product_id
 * @property string|null $name
 * @property string $sku
 * @property int|null $cost_minor
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 * @property-read Product $product
 * @property-read Collection<int, VariantBarcode> $barcodes
 * @property-read Collection<int, VariantPrice> $prices
 */
class ProductVariant extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['product_id', 'name', 'sku', 'cost_minor', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_minor' => 'integer',
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<VariantBarcode, $this>
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(VariantBarcode::class, 'variant_id')->orderBy('created_at');
    }

    /**
     * @return HasMany<VariantPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(VariantPrice::class, 'variant_id');
    }
}
