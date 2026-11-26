<?php

namespace App\Domain\Identity\OneTimeCodes;

use App\Domain\Identity\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Checks and consumes a one-time code. The latest unexpired code for the
 * phone and purpose allows 5 attempts; a correct code works once.
 */
final class VerifyOneTimeCode
{
    public const int MAX_ATTEMPTS = 5;

    public function handle(PhoneNumber $phone, OneTimeCodePurpose $purpose, string $code): bool
    {
        if (preg_match('/^\d{6}$/D', $code) !== 1) {
            return false;
        }

        return DB::transaction(function () use ($phone, $purpose, $code): bool {
            $record = OneTimeCode::query()
                ->where('phone', $phone->e164)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->latest('created_at')
                ->lockForUpdate()
                ->first();

            if ($record === null || $record->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            if (! Hash::check($code, $record->code_hash)) {
                $record->increment('attempts');

                return false;
            }

            $record->forceFill(['consumed_at' => now()])->save();

            return true;
        });
    }
}
