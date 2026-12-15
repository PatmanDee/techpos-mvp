<?php

namespace App\Domain\Sales\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A sale undone on the till that made it, the same day, with a manager's
 * PIN (RET-06, ADR 0026). The sale is never changed: this row and its
 * reversing stock and cash movements undo it exactly, at its stored
 * amounts (ADR 0004).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $device_id
 * @property string $sale_id
 * @property string|null $cashier_membership_id
 * @property string|null $approved_by_membership_id
 * @property string|null $reason
 * @property string|null $shift_id ADR 0034: the till shift it was voided in
 * @property Carbon $device_created_at
 * @property Carbon $server_received_at
 */
class SaleVoid extends Model
{
    use AppendOnly, BelongsToBusiness;

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['business_id', 'server_received_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'device_created_at' => 'datetime',
            'server_received_at' => 'datetime',
        ];
    }

    /**
     * Rows the server stored before this one: earlier uploads first, then,
     * within one upload, by id (UUIDv7, so device time). The comparison
     * stays in the database, so no microsecond is lost on the way.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function storedBefore(Builder $query, self $other): void
    {
        $query->whereRaw('(server_received_at, id) < (select server_received_at, id from sale_voids where id = ?)', [$other->id]);
    }
}
