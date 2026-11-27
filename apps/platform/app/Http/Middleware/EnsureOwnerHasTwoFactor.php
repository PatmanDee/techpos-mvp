<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor authentication is mandatory for owners (ADR 0005, spec 13.6).
 * An owner of the current business who has not turned it on is sent to the
 * security settings until they do.
 */
class EnsureOwnerHasTwoFactor
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $membership = SetTenantContext::membership($request);

        if ($user instanceof User
            && $membership !== null
            && $membership->role->isOwner()
            && ! $user->hasEnabledTwoFactorAuthentication()) {
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => __('Owners must turn on two-factor authentication to continue.'),
            ]);

            return to_route('security.edit');
        }

        return $next($request);
    }
}
