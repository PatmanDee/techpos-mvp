<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\ResetPassword;
use App\Domain\Identity\OneTimeCodes\IssueOneTimeCode;
use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\TooManyCodeRequests;
use App\Domain\Identity\PhoneNumber;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Resetting a forgotten password with a one-time code (ADR 0011).
 */
class PasswordResetController extends Controller
{
    private const string SESSION_PHONE = 'password_reset.phone';

    public function create(): Response
    {
        return Inertia::render('auth/forgot-password');
    }

    /**
     * Always moves on to the reset screen, so it reveals nothing about which
     * numbers have accounts.
     */
    public function sendCode(Request $request, IssueOneTimeCode $issue): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $input = $request->string('phone')->value();

        if (PhoneNumber::isValid($input)) {
            $phone = PhoneNumber::parse($input);
            $hasAccount = User::query()->where('phone', $phone->e164)->whereNotNull('password')->exists();

            if ($hasAccount) {
                try {
                    $issue->handle($phone, OneTimeCodePurpose::PasswordReset);
                } catch (TooManyCodeRequests) {
                    // Same answer as for unknown numbers.
                }
            }
        }

        $request->session()->put(self::SESSION_PHONE, $input);

        return to_route('password.reset');
    }

    public function edit(Request $request): Response
    {
        $phone = $request->session()->get(self::SESSION_PHONE);

        return Inertia::render('auth/reset-password', [
            'phone' => is_string($phone) ? $phone : null,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function update(ResetPasswordRequest $request, ResetPassword $reset): RedirectResponse
    {
        $input = $request->string('phone')->value();

        $done = PhoneNumber::isValid($input) && $reset->handle(
            PhoneNumber::parse($input),
            $request->string('code')->trim()->value(),
            $request->string('password')->value(),
        );

        if (! $done) {
            throw ValidationException::withMessages(['code' => __('That code is wrong or has expired.')]);
        }

        $request->session()->forget(self::SESSION_PHONE);

        return to_route('login')->with('status', __('Your password has been changed. Log in with your new password.'));
    }
}
