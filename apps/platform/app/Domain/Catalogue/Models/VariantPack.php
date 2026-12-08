<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A pack of a variant (PRD-03, ADR 0020): `factor` base units sold or
 * bought together ("Case", 24), with its own barcodes and optional prices.
 * Stock stays in the base unit. Archived, never deleted: sales and stock
 * received will refer to it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $variant_id
 * @property string $name
 * @property string $factor Decimal string with 3 places, as stored.
 * @property bool $sold
 * @property bool $bought
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 * @property-read Collection<int, VariantBarcode> $barcodes
 * @property-read Collection<int, VariantPrice> $prices
 */
class VariantPack extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['variant_id', 'name', 'factor', 'sold', 'bought', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sold' => 'boolean',
            'bought' => 'boolean',
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<VariantBarcode, $this>
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(VariantBarcode::class, 'pack_id')->orderBy('created_at');
    }

    /**
     * @return HasMany<VariantPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(VariantPrice::class, 'pack_id')->whereNull('store_id');
    }

    /**
     * The pack's prices of particular shops (LOC-01, ADR 0021).
     *
     * @return HasMany<VariantPrice, $this>
     */
    public function shopPrices(): HasMany
    {
        return $this->hasMany(VariantPrice::class, 'pack_id')->whereNotNull('store_id');
    }
}
