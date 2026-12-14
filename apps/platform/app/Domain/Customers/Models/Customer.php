<?php

namespace App\Domain\Customers\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A customer (CUS-01, ADR 0031). Archived, never deleted: sales keep
 * pointing at them. Erasing (CUS-05) clears the personal fields and keeps
 * the row. A customer a till added with a phone someone already had is
 * kept, without the phone, and merged into that customer: their sales
 * and consents count there.
 *
 * @property string $id
 * @property string $business_id
 * @property string $name
 * @property string|null $phone E.164
 * @property string|null $email
 * @property string|null $address
 * @property string|null $tin
 * @property string|null $vat_number
 * @property string|null $notes
 * @property string|null $customer_group_id
 * @property string|null $price_level_id
 * @property bool $consents_details
 * @property bool $consents_messages
 * @property string $created_via
 * @property string|null $created_by_membership_id
 * @property string|null $device_id
 * @property Carbon|null $device_created_at
 * @property string|null $merged_into_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 * @property Carbon|null $erased_at
 * @property-read CustomerGroup|null $group
 */
class Customer extends Model
{
    use BelongsToBusiness, HasUuids;

    /** The fields a person edits; everything else is set by the actions. */
    public const array PROFILE = ['name', 'phone', 'email', 'address', 'tin', 'vat_number', 'notes', 'customer_group_id', 'price_level_id'];

    protected $fillable = self::PROFILE;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'consents_details' => 'boolean',
            'consents_messages' => 'boolean',
            'device_created_at' => 'datetime',
            'archived_at' => 'datetime',
            'erased_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CustomerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
    }

    /**
     * Customers a person sees in lists: not merged into another, not erased.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $query->whereNull('merged_into_id')->whereNull('erased_at');
    }

    /**
     * This customer's id and the ids of customers merged into them: their
     * sales are all this customer's.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $merged = self::query()->where('merged_into_id', $this->id)->pluck('id')->all();

        return [$this->id, ...array_values(array_filter($merged, is_string(...)))];
    }
}
