<?php

namespace App\Http\Middleware;

use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operator console (ADR 0015). Anyone else gets "not found", so the
 * console does not reveal itself. Operators must use 2FA. Inside, the
 * request reads across businesses and belongs to none.
 */
class EnsurePlatformOperator
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->is_platform_operator) {
            abort(404);
        }

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => __('Operators must turn on two-factor authentication to continue.'),
            ]);

            return to_route('security.edit');
        }

        $this->tenant->forget();
        $this->tenant->setUser($user->id);
        $this->tenant->setPlatformOperator(true);
        $request->attributes->remove(SetTenantContext::MEMBERSHIP);

        return $next($request);
    }
}
