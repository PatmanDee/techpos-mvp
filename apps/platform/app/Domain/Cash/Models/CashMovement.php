<?php

namespace App\Domain\Cash\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Cash into or out of one till's drawer in one currency (spec 6.9,
 * ADR 0004, ADR 0026). Written only by the server, from sales, refunds and
 * voids, and from a till's pay-ins, pay-outs and drops, into the shift
 * they happened in (ADR 0034).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $device_id
 * @property string|null $shift_id
 * @property string $currency
 * @property int $amount_minor
 * @property string $reason sale | refund | void | pay_in | pay_out | drop | account_payment
 * @property string $source_type
 * @property string $source_id
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
class CashMovement extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['store_id', 'device_id', 'shift_id', 'currency', 'amount_minor', 'reason', 'source_type', 'source_id', 'occurred_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
