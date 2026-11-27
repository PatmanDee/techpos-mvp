<?php

namespace App\Http\Controllers\Business;

use App\Domain\Identity\BackOfficeAccess;
use App\Domain\Identity\Models\Membership;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Choosing which business the back office works in (ADR 0011).
 */
class CurrentBusinessController extends Controller
{
    public function index(Request $request, BackOfficeAccess $access): Response|RedirectResponse
    {
        $memberships = $access->memberships($this->user($request));

        if ($memberships === []) {
            return to_route('onboarding.create');
        }

        return Inertia::render('businesses/index', [
            'businesses' => array_map(fn (Membership $membership): array => [
                'id' => $membership->business_id,
                'name' => $membership->business->name,
                'trading_name' => $membership->business->trading_name,
                'role' => $membership->role->name,
            ], $memberships),
            'currentBusinessId' => SetTenantContext::membership($request)?->business_id,
        ]);
    }

    public function update(Request $request, BackOfficeAccess $access): RedirectResponse
    {
        $request->validate(['business_id' => ['required', 'string', 'max:64']]);

        $membership = $access->membership($this->user($request), $request->string('business_id')->value());

        if ($membership === null) {
            throw ValidationException::withMessages(['business_id' => __('You cannot open that business.')]);
        }

        $request->session()->put(SetTenantContext::SESSION_KEY, $membership->business_id);

        return to_route('dashboard');
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
