<?php

namespace App\Domain\Expenses\Models;

use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Money spent running the business (EXP-01, SHF-03, ADR 0035), for a shop
 * or the whole business, at a rate stored once. Append-only (ADR 0004): a
 * correction is a reversing row, with the same rate and day.
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $store_id
 * @property ExpenseCategory $category
 * @property string $currency
 * @property int $amount_minor
 * @property string $rate
 * @property string $method
 * @property string|null $payment_method_id
 * @property Carbon $spent_on
 * @property string|null $note
 * @property string|null $photo_path
 * @property string|null $membership_id
 * @property string|null $cash_event_id
 * @property string|null $reverses_id
 * @property Carbon|null $created_at
 */
class Expense extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id', 'category', 'currency', 'amount_minor', 'rate', 'method', 'payment_method_id', 'spent_on',
        'note', 'photo_path', 'membership_id', 'cash_event_id', 'reverses_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ExpenseCategory::class,
            'amount_minor' => 'integer',
            'rate' => 'decimal:6',
            'spent_on' => 'date:Y-m-d',
            'created_at' => 'datetime',
        ];
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount_minor, $this->currency);
    }
}
