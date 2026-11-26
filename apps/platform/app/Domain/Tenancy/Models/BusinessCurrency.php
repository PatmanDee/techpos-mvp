<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A currency the business has enabled (CUR-01, ADR 0002): any number of
 * them, each with its smallest cash denomination.
 *
 * @property string $id
 * @property string $business_id
 * @property string $currency
 * @property bool $is_transaction_currency
 * @property int|null $smallest_cash_minor
 * @property int $position
 * @property Carbon|null $archived_at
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
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }
}
