<?php

namespace App\Domain\Customers;

/**
 * CUS-02, ADR 0031: what a customer agrees to. Keeping their details is
 * needed to add them at all; messages (WhatsApp, with SMS as the fallback)
 * are optional and start off. Marketing is a later purpose (P3).
 */
enum ConsentPurpose: string
{
    case Details = 'details';
    case Messages = 'messages';

    /** The customers column that caches the newest consent of this purpose. */
    public function column(): string
    {
        return 'consents_'.$this->value;
    }
}
