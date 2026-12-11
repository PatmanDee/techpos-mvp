<?php

namespace App\Domain\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What ZimOrbit operators did (ADR 0015): add a client, issue a first
 * password, grant the operator flag. Append-only, like the business audit
 * log (ADR 0004); a database trigger enforces it.
 *
 * @property string $id
 * @property string|null $operator_user_id
 * @property string $action
 * @property string|null $business_id
 * @property string|null $subject_user_id
 * @property array<string, mixed>|null $after
 * @property array<string, mixed>|null $context
 * @property Carbon $created_at
 */
class PlatformAuditEntry extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'platform_audit_log';

    protected $fillable = ['operator_user_id', 'action', 'business_id', 'subject_user_id', 'after', 'context'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'after' => 'array',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The platform audit log is append-only.'));
        static::deleting(fn () => throw new LogicException('The platform audit log is append-only.'));
    }
}
