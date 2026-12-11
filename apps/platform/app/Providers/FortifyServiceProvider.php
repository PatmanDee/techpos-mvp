<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Domain\Identity\Actions\SendPhoneVerificationCode;
use App\Domain\Identity\PhoneNumber;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

/**
 * Back office sign-in by phone number and password (ADR 0005).
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::authenticateUsing($this->authenticate(...));

        // ONB-01: a new account must prove its phone with a one-time code.
        Event::listen(function (Registered $event): void {
            if ($event->user instanceof User) {
                $this->app->make(SendPhoneVerificationCode::class)->handle($event->user);
            }
        });

        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Accepts the phone in any common format; refuses unknown numbers and
     * wrong passwords alike, without revealing which.
     */
    private function authenticate(Request $request): ?User
    {
        $phone = self::normalisedPhone($request->input('phone'));
        $password = $request->input('password');

        if ($phone === null || ! is_string($password)) {
            return null;
        }

        $user = User::query()->where('phone', $phone)->first();

        // Staff added by phone have no password: they use a PIN on registered
        // devices and never sign in to the back office.
        if ($user === null || $user->password === null) {
            return null;
        }

        if (! Hash::check($password, $user->password)) {
            return null;
        }

        // ADR 0015: a first password from an operator is only good for a few days.
        if ($user->hasExpiredFirstPassword()) {
            throw ValidationException::withMessages([
                'phone' => __('Your first password has expired. Ask ZimOrbit for a new one.'),
            ]);
        }

        return $user;
    }

    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'status' => $request->session()->get('status'),
            'canRegister' => config()->boolean('pos.sign_up.open'),
        ]));

        // ADR 0015: clients are added from the operator console; public
        // sign-up is off unless POS_SIGN_UP_OPEN is set.
        Fortify::registerView(function () {
            abort_unless(config()->boolean('pos.sign_up.open'), 404);

            return Inertia::render('auth/register');
        });

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            $loginId = $request->session()->get('login.id');

            return Limit::perMinute(5)->by(is_string($loginId) ? $loginId : $request->ip());
        });

        // Asking for and trying one-time codes; each code has its own limits too.
        RateLimiter::for('one-time-codes', fn (Request $request) => Limit::perMinute(6)->by('otp|'.$request->ip()));

        // Keyed on the normalised number, so writing it differently does not
        // reset the limit.
        RateLimiter::for('login', function (Request $request) {
            $phone = self::normalisedPhone($request->input('phone'))
                ?? Str::lower((string) json_encode($request->input('phone')));

            return Limit::perMinute(5)->by($phone.'|'.$request->ip());
        });
    }

    private static function normalisedPhone(mixed $input): ?string
    {
        return is_string($input) && PhoneNumber::isValid($input) ? PhoneNumber::parse($input)->e164 : null;
    }
}
