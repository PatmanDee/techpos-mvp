<?php

namespace App\Domain\Catalogue\Shared\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A business's suggestion for the shared catalogue (MIG-01, ADR 0023): a
 * GS1 barcode it saved, with the name and category it gave it. One per
 * business and barcode, the latest save winning. A tenant row: only the
 * business and ZimOrbit operators see it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $barcode
 * @property string $name
 * @property string $name_key
 * @property string|null $category_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BarcodeSuggestion extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $table = 'catalogue_suggestions';

    protected $fillable = ['barcode', 'name', 'name_key', 'category_name'];
}
