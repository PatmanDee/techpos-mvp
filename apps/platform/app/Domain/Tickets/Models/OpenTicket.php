<?php

namespace App\Domain\Tickets\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Domain\Tickets\TicketStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An open ticket (TKT-01, ADR 0030): a cart saved on a till with no money
 * taken. Written once by the till; the server keeps the status, when it
 * closed and when it left the tills.
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string|null $device_id
 * @property int $number
 * @property string|null $created_by_membership_id
 * @property Carbon $device_created_at
 * @property TicketStatus $status
 * @property Carbon|null $closed_at
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class OpenTicket extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['store_id', 'device_id', 'number', 'created_by_membership_id', 'device_created_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'status' => TicketStatus::class,
            'device_created_at' => 'datetime',
            'closed_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }
}
