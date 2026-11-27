<?php

namespace App\Domain\Identity;

use App\Domain\Identity\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Answers which businesses a person may open in the back office (ADR 0011):
 * those where they have an active membership whose role grants
 * `backoffice.access`.
 *
 * Roles are only visible inside their own business (row-level security), so
 * each membership is read in that business's context.
 */
final readonly class BackOfficeAccess
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * The person's membership in one business, with its role and business
     * loaded, or null when it does not let them into the back office.
     */
    public function membership(User $user, string $businessId): ?Membership
    {
        if (! Str::isUuid($businessId)) {
            return null;
        }

        $membership = $this->tenant->runAs($businessId, fn (): ?Membership => Membership::query()
            ->with(['role', 'business'])
            ->where('user_id', $user->id)
            ->first());

        return $membership !== null && $membership->can(Permission::AccessBackOffice) ? $membership : null;
    }

    /**
     * Every business the person may open, oldest membership first. The
     * tenant context must have this person set as its user.
     *
     * @return list<Membership>
     */
    public function memberships(User $user): array
    {
        $businessIds = Membership::ownedByUserAcrossBusinesses($user)
            ->whereNull('deactivated_at')
            ->orderBy('id')
            ->pluck('business_id');

        $memberships = [];

        foreach ($businessIds as $businessId) {
            $membership = is_string($businessId) ? $this->membership($user, $businessId) : null;

            if ($membership !== null) {
                $memberships[] = $membership;
            }
        }

        return $memberships;
    }
}
