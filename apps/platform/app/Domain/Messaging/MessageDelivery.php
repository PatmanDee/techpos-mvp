<?php

namespace App\Domain\Messaging;

/**
 * What a sender did with a message: the way it went, its status, and for
 * a wa.me hand-over the link the person opens.
 */
final readonly class MessageDelivery
{
    public function __construct(
        public MessageChannel $channel,
        public MessageStatus $status,
        public ?string $link = null,
    ) {}
}
