<?php

namespace App\Domain\Shifts\Models;

use App\Domain\Shifts\CashEventKind;
use App\Domain\Shifts\CashEventReason;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A pay-in, pay-out, drop to the safe or no-sale opening at a till (SHF-02,
 * SHF-04, SHF-10, ADR 0034).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $device_id
 * @property string|null $shift_id
 * @property CashEventKind $kind
 * @property string|null $currency
 * @property int|null $amount_minor
 * @property CashEventReason|null $reason
 * @property string|null $note
 * @property string|null $expense_category SHF-03: as the till sent it, known or not
 * @property string|null $rate SHF-03: units of the currency per 1 base unit
 * @property string|null $membership_id
 * @property string|null $approved_by_membership_id
 * @property Carbon $device_created_at
 * @property Carbon $server_received_at
 */
class CashEvent extends Model
{
    use AppendOnly, BelongsToBusiness;

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CashEventKind::class,
            'reason' => CashEventReason::class,
            'amount_minor' => 'integer',
            'device_created_at' => 'datetime',
            'server_received_at' => 'datetime',
        ];
    }
}
