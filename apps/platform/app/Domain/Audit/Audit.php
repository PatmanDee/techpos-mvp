<?php

namespace App\Domain\Audit;

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;

/**
 * Writes the immutable audit log (LPV-03): every money, stock, permission
 * and access change. The actor, device and request come from the current
 * context, so callers only describe what happened.
 */
final readonly class Audit
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null): AuditLogEntry
    {
        $deviceId = Context::get('device_id');
        $subjectId = $subject?->getKey();

        return AuditLogEntry::query()->create([
            'actor_user_id' => $this->tenant->userId(),
            'device_id' => is_string($deviceId) ? $deviceId : null,
            'action' => $action,
            'subject_type' => $subject === null ? null : $subject->getMorphClass(),
            'subject_id' => is_string($subjectId) ? $subjectId : null,
            'before' => $before,
            'after' => $after,
            'context' => array_filter([
                'request_id' => Context::get('request_id'),
                'app_platform' => Context::get('app_platform'),
                'app_version' => Context::get('app_version'),
            ]),
        ]);
    }
}
