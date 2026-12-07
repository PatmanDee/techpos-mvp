<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One of up to five images of a product (PRD-01, ADR 0020), as WebP files
 * on a private disk: at most 800 px, and a 200 px thumbnail for the till's
 * tile. The first in order is the tile image (PRD-15).
 *
 * @property string $id
 * @property string $business_id
 * @property string $product_id
 * @property int $position
 * @property string $path
 * @property string $thumb_path
 * @property int $width
 * @property int $height
 * @property int $bytes
 * @property string|null $uploaded_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ProductImage extends Model
{
    use BelongsToBusiness, HasUuids;

    public const int MAX_PER_PRODUCT = 5;

    protected $fillable = ['product_id', 'position', 'path', 'thumb_path', 'width', 'height', 'bytes', 'uploaded_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'bytes' => 'integer',
        ];
    }
}
