<?php

namespace App\Domain\Messaging;

/**
 * handed_over: opened in the business's own WhatsApp; ZimOrbit cannot tell
 * whether it was sent. sent and failed come from a provider.
 */
enum MessageStatus: string
{
    case HandedOver = 'handed_over';
    case Sent = 'sent';
    case Failed = 'failed';
}
