<?php

namespace App\Domain\Payments;

use App\Support\Translation;

/**
 * A decision on an electronic payment (ADR 0036 part 4). No decision means
 * unverified. Slice 2 adds the results a provider's record gives.
 */
enum CheckResult: string
{
    /** Checked by a person without a provider's record, such as on the merchant phone. */
    case Accepted = 'accepted';

    /** The money did not come. Changes neither the sale, the cash-up nor profit. */
    case NotReceived = 'not_received';

    /** Takes a decision back; only ever on a payment_checks row, never in force. */
    case Undone = 'undone';

    public function label(): string
    {
        return Translation::line('backoffice.payment_checks.results.'.$this->value);
    }
}
