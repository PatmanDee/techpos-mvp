<?php

namespace App\Domain\Payments\Models;

use App\Domain\Money\Payments\FeeRule;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A fee rule (PAY-12, ADR 0019): what the business pays on a tender in
 * `currency` by an electronic method, the provider's percentage plus a
 * fixed amount in that currency, and IMTT at the national rate when the
 * business bears it; in force from `effective_at`. A rule of nothing clears
 * the one before it. Append-only (ADR 0004); a database trigger enforces it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $payment_method_id
 * @property string $currency
 * @property string $percent Decimal string with 4 places, as stored.
 * @property int $fixed_minor
 * @property bool $business_bears_imtt
 * @property CarbonImmutable $effective_at
 * @property string|null $set_by_user_id
 * @property int $seq Save order, set by the database.
 * @property CarbonImmutable $created_at
 */
class PaymentFeeRule extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['payment_method_id', 'currency', 'percent', 'fixed_minor', 'business_bears_imtt', 'effective_at', 'set_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fixed_minor' => 'integer',
            'business_bears_imtt' => 'boolean',
            'effective_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function fixed(): Money
    {
        return Money::ofMinor($this->fixed_minor, $this->currency);
    }

    /** The provider's part, for the money kernel (App\Domain\Money\Payments\PaymentFee). */
    public function providerRule(): FeeRule
    {
        return FeeRule::of($this->percent, $this->fixed());
    }
}
