<?php

namespace App\Domain\Tickets\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Tickets\TicketVersionKind;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One thing a till did to an open ticket (ADR 0030): saved its cart, opened
 * it, paid it, deleted it, merged it into another ticket, or started it
 * from lines split off another (TKT-02). Append-only; the flag is set on
 * insert.
 *
 * @property string $id
 * @property string $business_id
 * @property string $ticket_id
 * @property TicketVersionKind $kind
 * @property string|null $based_on_id
 * @property string|null $related_ticket_id
 * @property string|null $device_id
 * @property string|null $device_name
 * @property string|null $membership_id
 * @property string|null $approved_by_membership_id
 * @property string|null $name
 * @property string|null $currency
 * @property array<string, mixed>|null $cart
 * @property int|null $total_minor
 * @property string|null $sale_id
 * @property string|null $reason
 * @property string|null $flag
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
class OpenTicketVersion extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'ticket_id', 'kind', 'based_on_id', 'related_ticket_id', 'device_id', 'device_name', 'membership_id', 'approved_by_membership_id',
        'name', 'currency', 'cart', 'total_minor', 'sale_id', 'reason', 'flag', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TicketVersionKind::class,
            'cart' => 'array',
            'total_minor' => 'integer',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
