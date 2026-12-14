<?php

namespace App\Domain\Messaging\Fakes;

use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\MessageChannel;
use App\Domain\Messaging\MessageDelivery;
use App\Domain\Messaging\MessageStatus;
use App\Domain\Messaging\OutgoingMessage;

/**
 * For tests: keeps every message and reports it sent by WhatsApp, as a
 * provider would.
 */
final class FakeBusinessMessageSender implements SendsBusinessMessages
{
    /** @var list<OutgoingMessage> */
    public array $sent = [];

    public function send(OutgoingMessage $message): MessageDelivery
    {
        $this->sent[] = $message;

        return new MessageDelivery(MessageChannel::WhatsApp, MessageStatus::Sent);
    }
}
