<?php

namespace App\Domain\Credit\Models;

use App\Domain\Credit\AccountEntryKind;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line in a customer's credit book account (CRD-01 to CRD-03, ADR 0033).
 * Append-only (ADR 0004); written only by AccountLedger.
 *
 * @property string $id
 * @property string $business_id
 * @property string $customer_id
 * @property string $currency The account currency
 * @property int $amount_minor Above zero adds to what is owed
 * @property string $original_currency
 * @property int $original_minor
 * @property string|null $original_rate
 * @property string|null $account_rate
 * @property AccountEntryKind $kind
 * @property string $source_type
 * @property string $source_id
 * @property string $source_line_id
 * @property Carbon|null $due_at
 * @property string|null $store_id
 * @property string|null $device_id
 * @property string|null $membership_id
 * @property string|null $approved_by_membership_id
 * @property string|null $note
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 */
class AccountEntry extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_id', 'currency', 'amount_minor', 'original_currency', 'original_minor', 'original_rate', 'account_rate',
        'kind', 'source_type', 'source_id', 'source_line_id', 'due_at', 'store_id', 'device_id', 'membership_id',
        'approved_by_membership_id', 'note', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'original_minor' => 'integer',
            'kind' => AccountEntryKind::class,
            'due_at' => 'datetime',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
