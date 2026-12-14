<?php

namespace App\Domain\Sales\Models;

use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One part of the money a refund gave back (RET-02, RET-03): its rate and
 * converted amount are stored and never recomputed.
 *
 * @property string $id
 * @property string $business_id
 * @property string $refund_id
 * @property int $position
 * @property PayoutKind $kind
 * @property string|null $method
 * @property string|null $payment_method_id
 * @property string|null $reference
 * @property string $currency
 * @property int $amount_minor
 * @property string $rate
 * @property int $in_sale_currency_minor
 * @property string|null $exchange_sale_id RET-04: for an exchange payout, the new sale the credit pays for
 * @property Carbon $server_received_at
 */
class RefundPayout extends Model
{
    use AppendOnly, BelongsToBusiness;

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['business_id', 'server_received_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'kind' => PayoutKind::class,
            'amount_minor' => 'integer',
            'rate' => 'decimal:6',
            'in_sale_currency_minor' => 'integer',
            'server_received_at' => 'datetime',
        ];
    }
}
