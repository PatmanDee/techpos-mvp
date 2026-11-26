<?php

namespace App\Domain\Messaging;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use RuntimeException;

/**
 * Bound in production until a WhatsApp/SMS provider is configured, so codes
 * are never silently written to a production log.
 */
final class UnconfiguredOneTimeCodeSender implements SendsOneTimeCodes
{
    public function send(PhoneNumber $to, string $code, OneTimeCodePurpose $purpose): void
    {
        throw new RuntimeException('No WhatsApp/SMS provider is configured for one-time codes.');
    }
}
