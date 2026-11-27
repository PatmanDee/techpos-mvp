<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\VerifyOneTimeCode;
use App\Domain\Identity\PhoneNumber;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sets a new password when the password-reset code is right (ADR 0011).
 *
 * Only for people who already have a password: staff who use a PIN never
 * gain back-office access this way. The code proves the phone, so the phone
 * becomes verified. Two-factor authentication is untouched, and every other
 * browser is signed out.
 */
final readonly class ResetPassword
{
    public function __construct(private VerifyOneTimeCode $verify) {}

    public function handle(PhoneNumber $phone, string $code, string $newPassword): bool
    {
        $user = User::query()->where('phone', $phone->e164)->whereNotNull('password')->first();

        if ($user === null || ! $this->verify->handle($phone, OneTimeCodePurpose::PasswordReset, $code)) {
            return false;
        }

        $user->forceFill([
            'password' => $newPassword,
            'remember_token' => Str::random(60),
            'phone_verified_at' => $user->phone_verified_at ?? now(),
        ])->save();

        if (config('session.driver') === 'database') {
            DB::table(config()->string('session.table'))->where('user_id', $user->id)->delete();
        }

        return true;
    }
}
