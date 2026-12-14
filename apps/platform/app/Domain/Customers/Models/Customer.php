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
 * @property bool $credit_enabled CRD-01, ADR 0033
 * @property string|null $credit_currency The account currency, kept once set
 * @property int|null $credit_limit_minor
 * @property int|null $credit_terms_days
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
            'credit_enabled' => 'boolean',
            'credit_limit_minor' => 'integer',
            'credit_terms_days' => 'integer',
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
     * The customer, or the one they were merged into, followed up to five
     * hops (ADR 0031): where their wallet and account entries go. Null when
     * the server does not have them.
     */
    public static function survivor(string $customerId): ?self
    {
        $customer = self::query()->find($customerId);

        for ($hops = 0; $customer !== null && $customer->merged_into_id !== null && $hops < 5; $hops++) {
            $customer = self::query()->find($customer->merged_into_id);
        }

        return $customer;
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
