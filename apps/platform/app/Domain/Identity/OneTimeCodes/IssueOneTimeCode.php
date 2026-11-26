<?php

namespace App\Domain\Identity\OneTimeCodes;

use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sends a 6-digit code valid for 10 minutes, replacing any earlier unused
 * code for the same phone and purpose. At most 3 per phone and purpose in
 * 10 minutes, because every code costs money and can be used to harass.
 */
final readonly class IssueOneTimeCode
{
    public const int TTL_MINUTES = 10;

    public const int MAX_PER_WINDOW = 3;

    public function __construct(private SendsOneTimeCodes $sender) {}

    public function handle(PhoneNumber $phone, OneTimeCodePurpose $purpose): void
    {
        $key = "otp:{$purpose->value}:{$phone->e164}";

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_WINDOW)) {
            throw new TooManyCodeRequests(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, self::TTL_MINUTES * 60);

        OneTimeCode::query()
            ->where('phone', $phone->e164)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        OneTimeCode::query()->create([
            'phone' => $phone->e164,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        $this->sender->send($phone, $code, $purpose);
    }
}
