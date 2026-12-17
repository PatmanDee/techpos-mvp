<?php

namespace App\Domain\Payments;

use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\Models\Business;
use App\Features\PaymentChecks;
use Laravel\Pennant\Feature;

/**
 * Whether a business checks its electronic payments (ADR 0036): its plan
 * has the Payments module and the feature is turned on for it.
 */
final readonly class PaymentChecking
{
    public function __construct(private Entitlements $entitlements) {}

    public function isOn(Business $business): bool
    {
        return $this->entitlements->has($business->id, Module::Payments)
            && Feature::for($business)->active(PaymentChecks::class);
    }
}
