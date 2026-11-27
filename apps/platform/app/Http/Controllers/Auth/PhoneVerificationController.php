<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\SendPhoneVerificationCode;
use App\Domain\Identity\Actions\VerifyPhone;
use App\Domain\Identity\OneTimeCodes\TooManyCodeRequests;
use App\Domain\Identity\PhoneNumber;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ONB-01: entering the sign-up code sent to the phone.
 */
class PhoneVerificationController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);

        if ($user->hasVerifiedPhone()) {
            return to_route('dashboard');
        }

        return Inertia::render('auth/verify-phone', [
            'phone' => PhoneNumber::parse($user->phone)->masked(),
        ]);
    }

    public function store(Request $request, VerifyPhone $verify): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:16']]);

        if (! $verify->handle($this->user($request), $request->string('code')->trim()->value())) {
            throw ValidationException::withMessages(['code' => __('That code is wrong or has expired.')]);
        }

        return redirect()->intended(route('dashboard'));
    }

    public function resend(Request $request, SendPhoneVerificationCode $send): RedirectResponse
    {
        $user = $this->user($request);

        if ($user->hasVerifiedPhone()) {
            return to_route('dashboard');
        }

        try {
            $send->handle($user);
        } catch (TooManyCodeRequests) {
            throw ValidationException::withMessages([
                'code' => __('Too many codes requested. Please wait a few minutes before asking again.'),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('We sent you a new code.')]);

        return back();
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
