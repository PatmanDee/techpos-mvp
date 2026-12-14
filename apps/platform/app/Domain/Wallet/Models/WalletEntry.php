<?php

namespace App\Domain\Wallet\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Wallet\WalletEntryKind;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One credit or debit on a customer's store credit wallet (WAL-01,
 * ADR 0032). Append-only (ADR 0004); written only by WalletLedger.
 *
 * @property string $id
 * @property string $business_id
 * @property string $customer_id
 * @property string $currency
 * @property int $amount_minor
 * @property WalletEntryKind $kind
 * @property string $source_type
 * @property string $source_id
 * @property string $source_line_id
 * @property string|null $store_id
 * @property string|null $device_id
 * @property string|null $membership_id
 * @property string|null $note
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 */
class WalletEntry extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_id', 'currency', 'amount_minor', 'kind', 'source_type', 'source_id', 'source_line_id',
        'store_id', 'device_id', 'membership_id', 'note', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'kind' => WalletEntryKind::class,
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
