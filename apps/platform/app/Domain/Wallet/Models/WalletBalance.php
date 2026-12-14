<?php

namespace App\Domain\Wallet\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A customer's store credit in one currency (WAL-01, ADR 0032): the sum of
 * their entries, kept by WalletLedger and rebuilt by
 * `wallet:rebuild-balances`. Never the source of truth: the entries are.
 *
 * @property string $id
 * @property string $business_id
 * @property string $customer_id
 * @property string $currency
 * @property int $balance_minor Below zero when overdrawn
 * @property Carbon $last_entry_at
 * @property Carbon|null $updated_at
 */
class WalletBalance extends Model
{
    use BelongsToBusiness, HasUuids;

    public const CREATED_AT = null;

    protected $fillable = ['customer_id', 'currency', 'balance_minor', 'last_entry_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance_minor' => 'integer',
            'last_entry_at' => 'datetime',
        ];
    }
}
