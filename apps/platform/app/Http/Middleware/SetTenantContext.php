<?php

namespace App\Http\Middleware;

use App\Domain\Identity\BackOfficeAccess;
use App\Domain\Identity\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the tenant context for a back-office request (ADR 0003, ADR 0011).
 *
 * The chosen business lives in the session, but the session is never
 * trusted: on every request it is checked against the person's memberships.
 * Someone with exactly one business gets it without choosing.
 */
class SetTenantContext
{
    public const string SESSION_KEY = 'current_business_id';

    /** Request attribute holding the current Membership (with role and business). */
    public const string MEMBERSHIP = 'current_membership';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly BackOfficeAccess $access,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Start clean: nothing from an earlier request or job may carry over.
        if ($this->tenant->businessId() !== null || $this->tenant->userId() !== null) {
            $this->tenant->forget();
        }

        $user = $request->user();

        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $this->tenant->setUser($user->id);

        $membership = $this->chosen($request, $user) ?? $this->onlyOne($request, $user);

        if ($membership !== null) {
            $this->tenant->setBusiness($membership->business_id);
            $request->attributes->set(self::MEMBERSHIP, $membership);
            $this->recordVisit($membership);
        }

        return $next($request);
    }

    public static function membership(Request $request): ?Membership
    {
        $membership = $request->attributes->get(self::MEMBERSHIP);

        return $membership instanceof Membership ? $membership : null;
    }

    /**
     * The current membership of a request that passed the `business` gate.
     */
    public static function requireMembership(Request $request): Membership
    {
        return self::membership($request) ?? abort(403);
    }

    /**
     * Client health for the operator console (ADR 0016): when someone last
     * opened this business's back office. Written at most every 15 minutes.
     */
    private function recordVisit(Membership $membership): void
    {
        if ($membership->last_seen_at !== null && $membership->last_seen_at->isAfter(now()->subMinutes(15))) {
            return;
        }

        $now = now();
        Membership::query()->whereKey($membership->id)->toBase()->update(['last_seen_at' => $now]);
        $membership->setRawAttributes([...$membership->getAttributes(), 'last_seen_at' => $now], true);
    }

    private function chosen(Request $request, User $user): ?Membership
    {
        $businessId = $request->session()->get(self::SESSION_KEY);

        if ($businessId === null) {
            return null;
        }

        $membership = is_string($businessId) ? $this->access->membership($user, $businessId) : null;

        if ($membership === null) {
            $request->session()->forget(self::SESSION_KEY);
        }

        return $membership;
    }

    private function onlyOne(Request $request, User $user): ?Membership
    {
        $memberships = $this->access->memberships($user);

        if (count($memberships) !== 1) {
            return null;
        }

        $request->session()->put(self::SESSION_KEY, $memberships[0]->business_id);

        return $memberships[0];
    }
}
