<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Identity\Models\Membership;
use App\Domain\Platform\FirstPassword;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * ADR 0015: a new first password for a client's owner, when the first one
 * was lost or expired. 2FA, once set up, stays on: a new password never
 * bypasses it.
 */
final readonly class IssueFirstPassword
{
    public function __construct(
        private PlatformAudit $audit,
        private TenantContext $tenant,
    ) {}

    /**
     * @return array{owner: User, first_password: string}
     */
    public function handle(User $operator, Business $business): array
    {
        $owner = self::ownerOf($this->tenant, $business) ?? abort(404);

        return DB::transaction(function () use ($operator, $business, $owner): array {
            $password = FirstPassword::issueTo($owner);
            $this->audit->record($operator, 'client.first_password_issued', $business->id, $owner);

            return ['owner' => $owner, 'first_password' => $password];
        });
    }

    /**
     * The business's longest-standing active owner, read inside that business.
     */
    public static function ownerOf(TenantContext $tenant, Business $business): ?User
    {
        return $tenant->runAs($business->id, function (): ?User {
            $owners = Membership::query()
                ->with(['user', 'role'])
                ->whereNull('deactivated_at')
                ->orderBy('created_at')
                ->get()
                ->filter(fn (Membership $membership): bool => $membership->role->isOwner());

            return $owners->first()?->user;
        });
    }
}
