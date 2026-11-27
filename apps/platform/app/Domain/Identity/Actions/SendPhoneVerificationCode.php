<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\OneTimeCodes\IssueOneTimeCode;
use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\TooManyCodeRequests;
use App\Models\User;

/**
 * ONB-01: sends the sign-up code that proves a person holds their phone.
 */
final readonly class SendPhoneVerificationCode
{
    public function __construct(private IssueOneTimeCode $issue) {}

    /**
     * @throws TooManyCodeRequests
     */
    public function handle(User $user): void
    {
        $phone = $user->phoneNumber();

        // Till-only staff have no phone to verify (ADR 0015).
        if ($user->hasVerifiedPhone() || $phone === null) {
            return;
        }

        $this->issue->handle($phone, OneTimeCodePurpose::SignUp);
    }
}
