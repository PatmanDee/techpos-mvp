<?php

namespace App\Domain\Purchasing\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A supplier (SUP-01, ADR 0028): who stock is bought from. Archived, never
 * deleted: goods received keep pointing at it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $name
 * @property string|null $contact_name
 * @property string|null $phone
 * @property string|null $whatsapp E.164
 * @property string|null $email
 * @property string|null $address
 * @property int|null $terms_days
 * @property string|null $currency
 * @property string|null $vat_number
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 */
class Supplier extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['name', 'contact_name', 'phone', 'whatsapp', 'email', 'address', 'terms_days', 'currency', 'vat_number', 'note'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'terms_days' => 'integer',
            'archived_at' => 'datetime',
        ];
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
