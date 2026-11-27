<?php

namespace App\Domain\Sync\Data;

/**
 * The answer to one upload (spec 9.3): the ids stored, and every item with
 * a reason, whether it was stored with a flag or refused. The device may
 * clear the whole batch from its queue once it has this answer.
 */
final readonly class UploadResult
{
    /**
     * @param  list<string>  $acked
     * @param  list<array{id: string|null, reason: string}>  $flagged
     */
    public function __construct(
        public array $acked,
        public array $flagged,
    ) {}

    /**
     * @return array{acked: list<string>, flagged: list<array{id: string|null, reason: string}>}
     */
    public function toArray(): array
    {
        return ['acked' => $this->acked, 'flagged' => $this->flagged];
    }
}
