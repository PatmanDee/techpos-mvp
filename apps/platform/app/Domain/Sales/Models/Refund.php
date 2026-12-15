<?php

namespace App\Domain\Sales\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Money and goods given back against a sale (RET-01 to RET-06, ADR 0026).
 * Append-only. Points at the sale by id only: a refund that arrives before
 * its sale is kept and flagged (ADR 0006).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $device_id
 * @property string $sale_id
 * @property string|null $cashier_membership_id
 * @property string|null $approved_by_membership_id
 * @property string $receipt_number
 * @property string $currency
 * @property string $base_currency
 * @property string $rate
 * @property int $total_minor
 * @property int $tax_minor
 * @property int $rounding_minor
 * @property string|null $reason
 * @property string|null $customer_id WAL-03: whose wallet, when the sale had no customer
 * @property string|null $shift_id ADR 0034: the till shift it was paid back in
 * @property Carbon $device_created_at
 * @property Carbon $server_received_at
 * @property-read Collection<int, RefundLine> $lines
 * @property-read Collection<int, RefundPayout> $payouts
 */
class Refund extends Model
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
            'rate' => 'decimal:6',
            'total_minor' => 'integer',
            'tax_minor' => 'integer',
            'rounding_minor' => 'integer',
            'device_created_at' => 'datetime',
            'server_received_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<RefundLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(RefundLine::class)->orderBy('position');
    }

    /**
     * @return HasMany<RefundPayout, $this>
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(RefundPayout::class)->orderBy('position');
    }

    /**
     * Rows the server stored before this one: earlier uploads first, then,
     * within one upload, by id (UUIDv7, so device time). The comparison
     * stays in the database, so no microsecond is lost on the way.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function storedBefore(Builder $query, self $other): void
    {
        $query->whereRaw('(server_received_at, id) < (select server_received_at, id from refunds where id = ?)', [$other->id]);
    }
}
