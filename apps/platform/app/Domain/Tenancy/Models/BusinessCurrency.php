<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Money\PriceStep;
use App\Domain\Money\RoundingDirection;
use App\Domain\Tenancy\BelongsToBusiness;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A currency the business has enabled (CUR-01, ADR 0002): any number of
 * them, each with its smallest cash denomination and the step its
 * worked-out prices are rounded to (CUR-05, ADR 0018).
 *
 * @property string $id
 * @property string $business_id
 * @property string $currency
 * @property bool $is_transaction_currency
 * @property int|null $smallest_cash_minor
 * @property int|null $price_step_minor
 * @property RoundingDirection $price_rounding
 * @property int $position
 * @property Carbon|null $archived_at
 * @property list<int>|null $cash_denominations SHF-05, ADR 0034: notes and coins counted; null for the defaults
 * @property int|null $variance_threshold_minor SHF-07, ADR 0034: null for the default
 */
class BusinessCurrency extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['currency', 'is_transaction_currency', 'smallest_cash_minor', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_transaction_currency' => 'boolean',
            'smallest_cash_minor' => 'integer',
            'price_step_minor' => 'integer',
            'price_rounding' => RoundingDirection::class,
            'position' => 'integer',
            'archived_at' => 'datetime',
            'cash_denominations' => 'array',
            'variance_threshold_minor' => 'integer',
        ];
    }

    /**
     * CUR-05: the money kernel's price step, or null to round worked-out
     * prices to the minor unit.
     */
    public function priceStep(): ?PriceStep
    {
        return $this->price_step_minor === null
            ? null
            : new PriceStep(Money::ofMinor($this->price_step_minor, $this->currency), $this->price_rounding);
    }
}
