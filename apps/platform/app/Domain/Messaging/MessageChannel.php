<?php

namespace App\Domain\Messaging;

/**
 * NOT-01, NOT-02: how a message went. wa_link: handed to the business's
 * own WhatsApp through a wa.me link, sent by a person; whatsapp and sms:
 * sent by a provider (Stage 8).
 */
enum MessageChannel: string
{
    case WaLink = 'wa_link';
    case WhatsApp = 'whatsapp';
    case Sms = 'sms';
}
