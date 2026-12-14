<?php

namespace App\Domain\Messaging\Actions;

use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\MessageChannel;
use App\Domain\Messaging\MessageDelivery;
use App\Domain\Messaging\MessageKind;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Messaging\OutgoingMessage;
use App\Domain\Messaging\WaLinkMessageSender;
use Illuminate\Validation\ValidationException;

/**
 * NOT-01, NOT-05, ADR 0032 part 9: sends one message to a customer through
 * the bound sender and logs it, with no number and no text. Only to a
 * customer with a number who agreed to messages (CUS-02). The form's key is
 * the log row's id, so sending twice with one key sends once.
 */
final class SendCustomerMessage
{
    public function __construct(private SendsBusinessMessages $sender) {}

    public function handle(Customer $customer, MessageKind $kind, string $text, ?string $membershipId, string $key): MessageDelivery
    {
        $phone = $customer->phone;

        if ($phone === null || $phone === '') {
            throw ValidationException::withMessages(['key' => __('backoffice.messages.errors.no_phone')]);
        }

        if (! $customer->consents_messages) {
            throw ValidationException::withMessages(['key' => __('backoffice.messages.errors.no_consent')]);
        }

        $logged = BusinessMessage::query()->find($key);

        if ($logged !== null) {
            return new MessageDelivery(
                $logged->channel,
                $logged->status,
                $logged->channel === MessageChannel::WaLink ? WaLinkMessageSender::link($phone, $text) : null,
            );
        }

        $delivery = $this->sender->send(new OutgoingMessage($phone, $text, $kind));

        $message = new BusinessMessage([
            'customer_id' => $customer->id,
            'kind' => $kind,
            'channel' => $delivery->channel,
            'status' => $delivery->status,
            'membership_id' => $membershipId,
            'occurred_at' => now(),
        ]);
        $message->id = $key;
        $message->save();

        return $delivery;
    }
}
