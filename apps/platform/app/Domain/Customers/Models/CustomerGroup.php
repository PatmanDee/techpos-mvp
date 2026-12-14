<?php

namespace App\Domain\Customers\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A customer group (CUS-04, ADR 0031): a name, and the price level its
 * customers buy at unless a customer has their own. Archived, never
 * deleted.
 *
 * @property string $id
 * @property string $business_id
 * @property string $name
 * @property string|null $price_level_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 */
class CustomerGroup extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['name', 'price_level_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }
}
