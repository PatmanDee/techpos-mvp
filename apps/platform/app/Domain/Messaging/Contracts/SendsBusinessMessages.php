<?php

namespace App\Domain\Messaging\Contracts;

use App\Domain\Messaging\MessageDelivery;
use App\Domain\Messaging\OutgoingMessage;

/**
 * Sends a business's message to a customer (NOT-01, ADR 0032 part 9).
 * Until a WhatsApp Business provider is chosen (Stage 8), WaLinkMessageSender
 * is bound: it sends nothing and hands back a wa.me link. A provider sender
 * replaces it here, with SMS fallback (NOT-02), and nothing else changes.
 */
interface SendsBusinessMessages
{
    public function send(OutgoingMessage $message): MessageDelivery;
}
