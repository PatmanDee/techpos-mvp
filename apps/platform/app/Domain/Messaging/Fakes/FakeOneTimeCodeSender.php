<?php

namespace App\Domain\Messaging\Fakes;

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;

/**
 * Records codes instead of sending them. For tests.
 */
final class FakeOneTimeCodeSender implements SendsOneTimeCodes
{
    /** @var list<array{to: string, code: string, purpose: OneTimeCodePurpose}> */
    public array $sent = [];

    public function send(PhoneNumber $to, string $code, OneTimeCodePurpose $purpose): void
    {
        $this->sent[] = ['to' => $to->e164, 'code' => $code, 'purpose' => $purpose];
    }

    public function lastCodeFor(PhoneNumber $phone): ?string
    {
        $matching = array_filter($this->sent, fn (array $s): bool => $s['to'] === $phone->e164);

        return $matching === [] ? null : end($matching)['code'];
    }
}
