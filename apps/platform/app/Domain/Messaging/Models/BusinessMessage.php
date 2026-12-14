<?php

namespace App\Domain\Messaging\Models;

use App\Domain\Messaging\MessageChannel;
use App\Domain\Messaging\MessageKind;
use App\Domain\Messaging\MessageStatus;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One message to a customer, for usage counts (NOT-05, ADR 0032 part 9).
 * No phone number and no text. Append-only (ADR 0004).
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $customer_id
 * @property MessageKind $kind
 * @property MessageChannel $channel
 * @property MessageStatus $status
 * @property string|null $sale_id
 * @property string|null $store_id
 * @property string|null $device_id
 * @property string|null $membership_id
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 */
class BusinessMessage extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_id', 'kind', 'channel', 'status', 'sale_id', 'store_id', 'device_id', 'membership_id', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MessageKind::class,
            'channel' => MessageChannel::class,
            'status' => MessageStatus::class,
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
