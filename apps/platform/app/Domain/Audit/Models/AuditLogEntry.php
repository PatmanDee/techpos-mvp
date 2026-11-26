<?php

namespace App\Domain\Audit\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One immutable audit log entry (LPV-03, ADR 0004). Written through
 * App\Domain\Audit\Audit; never updated or deleted (a database trigger
 * enforces this as well).
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $actor_user_id
 * @property string|null $device_id
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property array<string, mixed>|null $context
 * @property Carbon $created_at
 */
class AuditLogEntry extends Model
{
    use BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'audit_log';

    protected $fillable = ['actor_user_id', 'device_id', 'action', 'subject_type', 'subject_id', 'before', 'after', 'context'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The audit log is append-only.'));
        static::deleting(fn () => throw new LogicException('The audit log is append-only.'));
    }
}
