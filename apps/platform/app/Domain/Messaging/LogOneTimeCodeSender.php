<?php

namespace App\Domain\Messaging;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use Illuminate\Support\Facades\Log;

/**
 * Local development only: writes the code to the log instead of sending it.
 */
final class LogOneTimeCodeSender implements SendsOneTimeCodes
{
    public function send(PhoneNumber $to, string $code, OneTimeCodePurpose $purpose): void
    {
        Log::info("One-time code for {$to}: {$code}", ['purpose' => $purpose->value]);
    }
}
