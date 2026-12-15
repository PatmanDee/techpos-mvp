<?php

namespace App\Domain\Sales\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A completed sale, created on a device and uploaded (spec 7.3, ADR 0002).
 * Append-only: a void or refund is a new, reversing record.
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $device_id
 * @property string|null $cashier_membership_id
 * @property string $receipt_number
 * @property string $currency
 * @property string $base_currency
 * @property string $rate
 * @property string|null $customer_id POS-07, ADR 0031: the customer attached at the till
 * @property bool $prices_include_tax
 * @property int $subtotal_minor
 * @property int $discount_minor
 * @property int $cart_discount_minor
 * @property int $tax_minor
 * @property int $total_minor
 * @property int $rounding_minor
 * @property string|null $price_level_id
 * @property string|null $price_level_approved_by_membership_id
 * @property string|null $credit_approved_by_membership_id CRD-02, ADR 0033
 * @property string|null $shift_id ADR 0034: the till shift it was sold in
 * @property string|null $cart_discount_approved_by_membership_id
 * @property Carbon $device_created_at
 * @property Carbon $server_received_at
 * @property-read Collection<int, SaleLine> $lines
 * @property-read Collection<int, SaleTender> $tenders
 * @property-read Collection<int, SaleChangePart> $changeParts
 */
class Sale extends Model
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
            'prices_include_tax' => 'boolean',
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'cart_discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'rounding_minor' => 'integer',
            'device_created_at' => 'datetime',
            'server_received_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<SaleLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class)->orderBy('position');
    }

    /**
     * @return HasMany<SaleTender, $this>
     */
    public function tenders(): HasMany
    {
        return $this->hasMany(SaleTender::class)->orderBy('position');
    }

    /**
     * @return HasMany<SaleChangePart, $this>
     */
    public function changeParts(): HasMany
    {
        return $this->hasMany(SaleChangePart::class)->orderBy('position');
    }
}
