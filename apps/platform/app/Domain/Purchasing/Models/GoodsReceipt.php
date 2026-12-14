<?php

namespace App\Domain\Purchasing\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Goods received (SUP-03, ADR 0028): stock bought into one shop, from a
 * supplier or not, with the costs in one currency at a stored rate.
 * Append-only: a mistake is undone by a reversal, another receipt whose
 * lines reverse the originals.
 *
 * @property string $id
 * @property string $business_id
 * @property int $number
 * @property string $store_id
 * @property string|null $supplier_id
 * @property string|null $supplier_invoice
 * @property Carbon|null $invoice_date
 * @property string $currency
 * @property string $rate_to_base Decimal string, 6 places
 * @property int $total_minor
 * @property int $total_base_minor
 * @property string|null $membership_id
 * @property string|null $note
 * @property string|null $reverses_receipt_id
 * @property string|null $purchase_order_id SUP-09: the order it was received against
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 * @property-read Collection<int, GoodsReceiptLine> $lines
 */
class GoodsReceipt extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'number', 'store_id', 'supplier_id', 'supplier_invoice', 'invoice_date', 'currency', 'rate_to_base',
        'total_minor', 'total_base_minor', 'membership_id', 'note', 'reverses_receipt_id', 'purchase_order_id', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'invoice_date' => 'date',
            'rate_to_base' => 'decimal:6',
            'total_minor' => 'integer',
            'total_base_minor' => 'integer',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * GRV-000012: the number people see and quote.
     */
    public function label(): string
    {
        return self::labelFor($this->number);
    }

    public static function labelFor(int $number): string
    {
        return 'GRV-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return HasMany<GoodsReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class, 'receipt_id')->orderBy('position');
    }
}
