<?php

namespace App\Domain\Credit\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A payment against a customer's account (CRD-03, ADR 0033), in any
 * currency the business uses, with what it takes off the account,
 * converted once at the rate of the day. Append-only (ADR 0004).
 *
 * @property string $id
 * @property string $business_id
 * @property string $customer_id
 * @property string|null $store_id
 * @property string|null $device_id
 * @property string|null $membership_id
 * @property string|null $payment_method_id
 * @property string $method
 * @property string $currency
 * @property int $amount_minor
 * @property string $rate
 * @property string $account_currency
 * @property int $account_minor
 * @property string $account_rate
 * @property string|null $reference
 * @property string|null $shift_id ADR 0034: the till shift a till payment was taken in
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 */
class AccountPayment extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_id', 'store_id', 'device_id', 'membership_id', 'payment_method_id', 'method', 'currency', 'amount_minor',
        'rate', 'account_currency', 'account_minor', 'account_rate', 'reference', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'account_minor' => 'integer',
            'rate' => 'decimal:6',
            'account_rate' => 'decimal:6',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
