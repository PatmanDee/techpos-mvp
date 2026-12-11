<?php

namespace App\Domain\Sales\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of a refund: a quantity of an original line, or the share of a
 * surcharge or method discount line that comes back with the goods
 * (quantity 0). Carries its own copy of the variant and pack, so stock
 * moves even when the original sale has not arrived.
 *
 * @property string $id
 * @property string $business_id
 * @property string $refund_id
 * @property int $position
 * @property string $sale_line_id
 * @property string|null $item_id
 * @property string|null $pack_id
 * @property string|null $pack_factor
 * @property string $name
 * @property string $quantity Decimal string, 3 places
 * @property int $total_minor
 * @property int $tax_minor
 * @property bool $restock RET-05: false when it came back damaged
 * @property Carbon $server_received_at
 */
class RefundLine extends Model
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
            'pack_factor' => 'decimal:3',
            'quantity' => 'decimal:3',
            'total_minor' => 'integer',
            'tax_minor' => 'integer',
            'restock' => 'boolean',
            'server_received_at' => 'datetime',
        ];
    }
}
