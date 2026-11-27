<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ONB-01: the back office stays closed until the sign-up code is entered.
 */
class EnsurePhoneIsVerified
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ! $user->hasVerifiedPhone()) {
            return redirect()->guest(route('phone.verify'));
        }

        return $next($request);
    }
}
