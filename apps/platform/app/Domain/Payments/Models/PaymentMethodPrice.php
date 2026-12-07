<?php

namespace App\Domain\Payments\Models;

use App\Domain\Money\Payments\MethodPriceRule;
use App\Domain\Payments\MethodPriceType;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A price per payment method (CUR-09, ADR 0019): a surcharge or discount on
 * the portion of a sale in `currency` paid by the method, a percentage plus
 * a fixed amount in that currency, in force from `effective_at`. A rule of
 * 0% and nothing fixed clears the one before it. Append-only (ADR 0004); a
 * database trigger enforces it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $payment_method_id
 * @property string $currency
 * @property MethodPriceType $type
 * @property string $percent Decimal string with 4 places, as stored.
 * @property int $fixed_minor
 * @property CarbonImmutable $effective_at
 * @property string|null $set_by_user_id
 * @property int $seq Save order, set by the database.
 * @property CarbonImmutable $created_at
 */
class PaymentMethodPrice extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['payment_method_id', 'currency', 'type', 'percent', 'fixed_minor', 'effective_at', 'set_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MethodPriceType::class,
            'fixed_minor' => 'integer',
            'effective_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function fixed(): Money
    {
        return Money::ofMinor($this->fixed_minor, $this->currency);
    }

    /** The money kernel's rule (App\Domain\Money\Payments\MethodPrice). */
    public function rule(): MethodPriceRule
    {
        return $this->type === MethodPriceType::Discount
            ? MethodPriceRule::discount($this->percent, $this->fixed())
            : MethodPriceRule::surcharge($this->percent, $this->fixed());
    }
}
