<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone who signed in with a first password from an operator chooses
 * their own before anything else (ADR 0015).
 */
class EnsurePasswordIsChosen
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->must_change_password) {
            return to_route('password.choose');
        }

        return $next($request);
    }
}
