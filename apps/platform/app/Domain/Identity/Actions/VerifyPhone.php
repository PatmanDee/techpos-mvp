<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\VerifyOneTimeCode;
use App\Domain\Identity\PhoneNumber;
use App\Models\User;

/**
 * ONB-01: marks the phone verified when the sign-up code is right.
 */
final readonly class VerifyPhone
{
    public function __construct(private VerifyOneTimeCode $verify) {}

    public function handle(User $user, string $code): bool
    {
        if ($user->hasVerifiedPhone()) {
            return true;
        }

        if (! $this->verify->handle(PhoneNumber::parse($user->phone), OneTimeCodePurpose::SignUp, $code)) {
            return false;
        }

        $user->forceFill(['phone_verified_at' => now()])->save();

        return true;
    }
}
