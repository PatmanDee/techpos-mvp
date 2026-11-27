<?php

namespace App\Domain\Sync\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One uploaded item and what happened to it (spec 9.3, ADR 0012). A
 * repeated idempotency key returns this result instead of applying the item
 * again. The raw payload is kept, so a refused item is never lost.
 *
 * @property string $id
 * @property string $business_id
 * @property string $device_id
 * @property string|null $idempotency_key
 * @property string|null $op
 * @property string|null $table_name
 * @property string|null $row_id
 * @property string $status
 * @property string|null $reason
 * @property list<string> $flags
 * @property array<string, mixed> $payload
 * @property Carbon|null $device_ts
 * @property Carbon $created_at
 */
class SyncUploadItem extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const string APPLIED = 'applied';

    public const string REFUSED = 'refused';

    public const UPDATED_AT = null;

    protected $fillable = ['device_id', 'idempotency_key', 'op', 'table_name', 'row_id', 'status', 'reason', 'flags', 'payload', 'device_ts'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'flags' => 'array',
            'payload' => 'array',
            'device_ts' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
