<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\VerifyOneTimeCode;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * The second factor for signing in on a till (ADR 0005): the authenticator
 * code, a recovery code (used once), or a new-device code sent by
 * WhatsApp/SMS.
 */
final readonly class CheckSecondFactor
{
    public function __construct(
        private TwoFactorAuthenticationProvider $totp,
        private VerifyOneTimeCode $oneTimeCodes,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $user, string $code): void
    {
        if ($user->two_factor_confirmed_at !== null && is_string($user->two_factor_secret)) {
            $secret = decrypt($user->two_factor_secret);

            if (is_string($secret) && $this->totp->verify($secret, $code)) {
                return;
            }

            if (in_array($code, $user->recoveryCodes(), true)) {
                $user->replaceRecoveryCode($code);

                return;
            }
        }

        $phone = $user->phoneNumber();

        if ($phone !== null && $this->oneTimeCodes->handle($phone, OneTimeCodePurpose::NewDevice, $code)) {
            return;
        }

        throw ValidationException::withMessages(['code' => __('The code is not valid.')]);
    }
}
