<?php

namespace App\Http\Middleware;

use App\Domain\Identity\BackOfficeAccess;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back-office pages work in one business. Without one, the person chooses
 * from their businesses, or creates their first (ONB-02).
 */
class EnsureBusinessIsChosen
{
    public function __construct(private readonly BackOfficeAccess $access) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (SetTenantContext::membership($request) !== null) {
            return $next($request);
        }

        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $this->access->memberships($user) === []
            ? to_route('onboarding.create')
            : to_route('businesses.index');
    }
}
