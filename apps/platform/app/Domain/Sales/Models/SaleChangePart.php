<?php

namespace App\Domain\Sales\Models;

use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One part of the change given for a sale: cash in any enabled currency,
 * or credit to the customer's wallet (ADR 0002, ADR 0009).
 *
 * @property string $id
 * @property string $business_id
 * @property string $sale_id
 * @property int $position
 * @property PayoutKind $kind
 * @property string $currency
 * @property int $amount_minor
 * @property string $rate
 * @property int $in_sale_currency_minor
 * @property Carbon $server_received_at
 */
class SaleChangePart extends Model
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
