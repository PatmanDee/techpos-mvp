<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tax\TaxCategory;
use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A product (PRD-01). What is sold and counted is one of its variants
 * (PRD-02); a simple product has one variant without a name. Archived,
 * never deleted: sales refer to it.
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $category_id
 * @property string $name
 * @property string|null $description
 * @property TaxCategory $tax_category
 * @property bool $available_for_sale
 * @property string|null $tile_colour
 * @property string $tile_shape
 * @property bool $tile_image
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 * @property-read Category|null $category
 * @property-read Collection<int, ProductVariant> $variants
 * @property-read Collection<int, ProductImage> $images
 */
class Product extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['category_id', 'name', 'description', 'tax_category', 'available_for_sale', 'tile_colour', 'tile_shape', 'tile_image'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_category' => TaxCategory::class,
            'available_for_sale' => 'boolean',
            'tile_image' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Active variants, in their order.
     *
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->whereNull('archived_at')->orderBy('position');
    }

    /**
     * Images in their order; the first is the tile image (PRD-15).
     *
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('position');
    }
}
