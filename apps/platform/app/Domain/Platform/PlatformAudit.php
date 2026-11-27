<?php

namespace App\Domain\Platform;

use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Models\User;
use Illuminate\Support\Facades\Context;

/**
 * Writes the operators' audit log (ADR 0015). Never records a password.
 */
final readonly class PlatformAudit
{
    /**
     * @param  array<string, mixed>|null  $after
     */
    public function record(?User $operator, string $action, ?string $businessId = null, ?User $subject = null, ?array $after = null): PlatformAuditEntry
    {
        return PlatformAuditEntry::query()->create([
            'operator_user_id' => $operator?->id,
            'action' => $action,
            'business_id' => $businessId,
            'subject_user_id' => $subject?->id,
            'after' => $after,
            'context' => array_filter([
                'request_id' => Context::get('request_id'),
                'source' => app()->runningInConsole() ? 'console' : 'web',
            ]),
        ]);
    }
}
