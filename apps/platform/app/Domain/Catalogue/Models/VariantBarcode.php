<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A barcode of a variant, unique in the business (PRD-01).
 *
 * @property string $id
 * @property string $business_id
 * @property string $variant_id
 * @property string $barcode
 * @property string|null $pack_id Null: the single unit.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class VariantBarcode extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['variant_id', 'pack_id', 'barcode'];
}
