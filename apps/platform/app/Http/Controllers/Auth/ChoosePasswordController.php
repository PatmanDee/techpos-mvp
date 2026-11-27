<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ADR 0015: replacing the first password an operator gave out. Shown at
 * first sign-in, before anything else.
 */
class ChoosePasswordController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request): Response|RedirectResponse
    {
        if (! $this->user($request)->must_change_password) {
            return to_route('dashboard');
        }

        return Inertia::render('auth/choose-password');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        $request->validate([
            'password' => [
                ...$this->passwordRules(),
                function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                    if (is_string($value) && $user->password !== null && Hash::check($value, $user->password)) {
                        $fail(__('Choose a password of your own, not the one you were given.'));
                    }
                },
            ],
        ]);

        $user->forceFill([
            'password' => $request->string('password')->value(),
            'must_change_password' => false,
            'first_password_expires_at' => null,
        ])->save();

        // They have just typed it: the 2FA setup page that follows need not
        // ask for it again.
        $request->session()->passwordConfirmed();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your password is set.')]);

        return to_route('dashboard');
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
