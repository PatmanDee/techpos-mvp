<?php

namespace App\Domain\Messaging;

/**
 * A message to one customer, as a sender gets it (NOT-01). The number and
 * the text are never stored.
 */
final readonly class OutgoingMessage
{
    /**
     * @param  string  $to  E.164, e.g. +263772123456
     */
    public function __construct(
        public string $to,
        public string $text,
        public MessageKind $kind,
    ) {}
}
