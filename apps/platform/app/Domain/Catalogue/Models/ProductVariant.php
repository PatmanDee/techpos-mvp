<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Catalogue\Unit;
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
 * @property Unit $unit
 * @property bool $open_price
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 * @property-read Product $product
 * @property-read Collection<int, VariantBarcode> $barcodes
 * @property-read Collection<int, VariantPrice> $prices
 * @property-read Collection<int, VariantPack> $packs
 */
class ProductVariant extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['product_id', 'name', 'sku', 'cost_minor', 'unit', 'open_price', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_minor' => 'integer',
            'unit' => Unit::class,
            'open_price' => 'boolean',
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
     * The single unit's barcodes; a pack has its own.
     *
     * @return HasMany<VariantBarcode, $this>
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(VariantBarcode::class, 'variant_id')->whereNull('pack_id')->orderBy('created_at');
    }

    /**
     * The single unit's prices; a pack has its own.
     *
     * @return HasMany<VariantPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(VariantPrice::class, 'variant_id')->whereNull('pack_id')->whereNull('store_id');
    }

    /**
     * The single unit's prices of particular shops (LOC-01, ADR 0021).
     *
     * @return HasMany<VariantPrice, $this>
     */
    public function shopPrices(): HasMany
    {
        return $this->hasMany(VariantPrice::class, 'variant_id')->whereNull('pack_id')->whereNotNull('store_id');
    }

    /**
     * Active packs, in their order (PRD-03).
     *
     * @return HasMany<VariantPack, $this>
     */
    public function packs(): HasMany
    {
        return $this->hasMany(VariantPack::class, 'variant_id')->whereNull('archived_at')->orderBy('position');
    }
}
