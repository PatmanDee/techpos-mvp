<?php

namespace App\Domain\Messaging\Contracts;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\PhoneNumber;

/**
 * Delivers a one-time code by WhatsApp, falling back to SMS (NOT-01,
 * NOT-02). The real provider is chosen in sprint 0; until then a fake (tests),
 * the log (local) or a refusing sender (production) is bound.
 */
interface SendsOneTimeCodes
{
    public function send(PhoneNumber $to, string $code, OneTimeCodePurpose $purpose): void;
}
