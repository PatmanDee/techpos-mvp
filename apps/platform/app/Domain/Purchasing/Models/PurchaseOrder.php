<?php

namespace App\Domain\Purchasing\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An order sent to a supplier (SUP-09, ADR 0028 part 10): what one shop
 * asked one supplier for, opened in the owner's own WhatsApp. Named for the
 * purchase orders of SUP-05 (phase 2), which add statuses and receiving
 * against lines. For now an order is written once and its status stays
 * "sent"; its lines are append-only.
 *
 * @property string $id
 * @property string $business_id
 * @property int $number
 * @property string $store_id
 * @property string $supplier_id
 * @property string $status
 * @property string $sent_via
 * @property string|null $sent_to E.164
 * @property string|null $membership_id
 * @property string|null $note
 * @property Carbon $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, PurchaseOrderLine> $lines
 */
class PurchaseOrder extends Model
{
    use BelongsToBusiness, HasUuids;

    public const string SENT = 'sent';

    public const string WHATSAPP = 'whatsapp';

    protected $fillable = ['number', 'store_id', 'supplier_id', 'status', 'sent_via', 'sent_to', 'membership_id', 'note', 'sent_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * PO-000012: the number people see and quote.
     */
    public function label(): string
    {
        return self::labelFor($this->number);
    }

    public static function labelFor(int $number): string
    {
        return 'PO-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return HasMany<PurchaseOrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class, 'order_id')->orderBy('position');
    }
}
