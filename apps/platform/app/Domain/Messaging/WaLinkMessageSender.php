<?php

namespace App\Domain\Messaging;

use App\Domain\Messaging\Contracts\SendsBusinessMessages;

/**
 * Sends nothing: hands back https://wa.me/<number>?text=… for the person
 * to open in the business's own WhatsApp (ADR 0028 part 10, ADR 0032
 * part 9). ZimOrbit cannot tell whether it went.
 */
final class WaLinkMessageSender implements SendsBusinessMessages
{
    public function send(OutgoingMessage $message): MessageDelivery
    {
        return new MessageDelivery(
            MessageChannel::WaLink,
            MessageStatus::HandedOver,
            self::link($message->to, $message->text),
        );
    }

    public static function link(string $to, string $text): string
    {
        return 'https://wa.me/'.ltrim($to, '+').'?text='.rawurlencode($text);
    }
}
