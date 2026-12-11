<?php

namespace App\Http\Middleware;

use App\Domain\Licensing\Entitlements;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR 0016: a suspended business's back office is read-only. Pages still
 * open, so the owner can see their data and their plan; anything that would
 * change data goes back with a message. Signing out and personal settings
 * are outside this gate.
 */
class EnsureLicenceAllowsChanges
{
    public function __construct(private readonly Entitlements $entitlements) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $membership = SetTenantContext::membership($request);

        if ($membership === null || $request->isMethodSafe()) {
            return $next($request);
        }

        if ($this->entitlements->state($membership->business_id)->isSuspended()) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => __('Your ZimOrbit licence is suspended, so nothing can be changed. Contact ZimOrbit to renew.'),
            ]);

            return back();
        }

        return $next($request);
    }
}
