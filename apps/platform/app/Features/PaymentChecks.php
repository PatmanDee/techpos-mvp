<?php

namespace App\Features;

use App\Domain\Tenancy\Models\Business;

/**
 * ADR 0036 slice 1: checking electronic payments by hand (PAY-10, PAY-11,
 * LPV-06): Sales ▸ Payment checks, the "checked" setting on payment methods,
 * the split on the shift summary and the notices in the bell. Back office
 * only; tills do not read it. Off until it has been checked in the browser.
 * Off, everything looks as before and the decisions already made are kept.
 */
final class PaymentChecks
{
    public function resolve(Business $business): bool
    {
        return false;
    }
}
