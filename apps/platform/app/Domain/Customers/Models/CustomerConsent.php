<?php

namespace App\Domain\Customers\Models;

use App\Domain\Customers\ConsentPurpose;
use App\Domain\Customers\ConsentSource;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One consent given or withdrawn (CUS-02, ADR 0031): the proof the Cyber
 * and Data Protection Act asks for. Append-only; the newest of each
 * purpose, by occurred_at, is cached on the customer.
 *
 * @property string $id
 * @property string $business_id
 * @property string $customer_id
 * @property ConsentPurpose $purpose
 * @property bool $granted
 * @property ConsentSource $source
 * @property string|null $wording
 * @property string|null $membership_id
 * @property string|null $device_id
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
class CustomerConsent extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    /** The wording read to the customer, kept in the translation files. */
    public const string WORDING = 'v1';

    protected $fillable = ['customer_id', 'purpose', 'granted', 'source', 'wording', 'membership_id', 'device_id', 'occurred_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => ConsentPurpose::class,
            'source' => ConsentSource::class,
            'granted' => 'boolean',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
