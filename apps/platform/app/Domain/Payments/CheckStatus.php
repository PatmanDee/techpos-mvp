<?php

namespace App\Domain\Payments;

use App\Support\Translation;

/**
 * What the Payment checks list can be filtered to (ADR 0036). A voided
 * sale's payment is listed apart, whatever was decided about it, because
 * the money may still have to go back.
 */
enum CheckStatus: string
{
    case Unverified = 'unverified';
    case Accepted = 'accepted';
    case NotReceived = 'not_received';
    case Reused = 'reused';
    case Voided = 'voided';

    public function label(): string
    {
        return Translation::line('backoffice.payment_checks.statuses.'.$this->value);
    }
}
