<?php

namespace App\Domain\Sales\Models;

use App\Domain\Sales\SaleLineKind;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of a sale, with the price and tax rate used at the time of sale.
 *
 * @property string $id
 * @property string $business_id
 * @property string $sale_id
 * @property int $position
 * @property string|null $item_id
 * @property string $name
 * @property int $unit_price_minor
 * @property string $quantity Decimal string, 3 places
 * @property string $tax_category
 * @property string $tax_rate Percent, 4 places
 * @property int $discount_minor
 * @property int $cart_discount_minor
 * @property int $amount_minor
 * @property int $tax_minor
 * @property int $total_minor
 * @property bool|null $price_includes_tax Overrides the sale setting; true for a method surcharge or discount
 * @property SaleLineKind|null $kind Null from apps before till slice 3
 * @property string|null $note
 * @property int|null $list_price_minor The till price before a price override
 * @property string|null $approved_by_membership_id
 * @property string|null $pack_id ADR 0020: the pack sold; null for a single or before Stage 5
 * @property string|null $pack_factor Base units in the pack at the time of sale
 * @property Carbon $server_received_at
 */
class SaleLine extends Model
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
            'unit_price_minor' => 'integer',
            'quantity' => 'decimal:3',
            'tax_rate' => 'decimal:4',
            'discount_minor' => 'integer',
            'cart_discount_minor' => 'integer',
            'amount_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'price_includes_tax' => 'boolean',
            'kind' => SaleLineKind::class,
            'list_price_minor' => 'integer',
            'pack_factor' => 'decimal:3',
            'server_received_at' => 'datetime',
        ];
    }
}
