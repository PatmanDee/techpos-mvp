<?php

namespace App\Domain\Sales\Models;

use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One payment towards a sale, in its own currency, with the rate and the
 * converted amount stored at the time of sale (CUR-03).
 *
 * @property string $id
 * @property string $business_id
 * @property string $sale_id
 * @property int $position
 * @property TenderKind $kind
 * @property string $method
 * @property string $currency
 * @property int $amount_minor
 * @property string $rate
 * @property int $in_sale_currency_minor
 * @property int|null $fee_minor
 * @property string|null $payment_method_id
 * @property string|null $reference PAY-10: transaction ID, slip or approval code, or transfer reference
 * @property string|null $refund_id RET-04: for an exchange tender, the refund whose credit pays it
 * @property Carbon $server_received_at
 */
class SaleTender extends Model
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
            'kind' => TenderKind::class,
            'amount_minor' => 'integer',
            'rate' => 'decimal:6',
            'in_sale_currency_minor' => 'integer',
            'fee_minor' => 'integer',
            'server_received_at' => 'datetime',
        ];
    }
}
