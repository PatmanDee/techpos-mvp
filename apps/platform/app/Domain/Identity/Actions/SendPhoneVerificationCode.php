<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\OneTimeCodes\IssueOneTimeCode;
use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\TooManyCodeRequests;
use App\Domain\Identity\PhoneNumber;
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
        if ($user->hasVerifiedPhone()) {
            return;
        }

        $this->issue->handle(PhoneNumber::parse($user->phone), OneTimeCodePurpose::SignUp);
    }
}
