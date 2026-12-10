<?php

namespace App\Domain\Sales;

use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentMethodKey;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleTender;

/**
 * PAY-10, ADR 0019, ADR 0025: an electronic tender carries a reference (the
 * EcoCash transaction ID, the card slip or approval code, the transfer
 * reference) when its method's settings say it needs one. The till asks for
 * it before the sale completes; this checks again when the sale arrives.
 *
 * The method is found by the tender's payment_method_id, then by its
 * built-in key. A method the server does not know is not checked: there is
 * nothing to say it needs a reference. Settings are read as they are now,
 * as CheckApprovals reads roles.
 */
final class CheckReferences
{
    /**
     * @return array<string, mixed> The tenders without a reference they need, by id; empty when none.
     */
    public function problems(Sale $sale): array
    {
        $missing = [];

        foreach ($sale->tenders as $tender) {
            if ($this->hasReference($tender)) {
                continue;
            }

            $method = $this->method($tender);

            if ($method !== null && $method->takesReference() && $method->needs_reference) {
                $missing[$tender->id] = $tender->method;
            }
        }

        return $missing === [] ? [] : ['tenders' => $missing];
    }

    private function hasReference(SaleTender $tender): bool
    {
        return $tender->reference !== null && trim($tender->reference) !== '';
    }

    private function method(SaleTender $tender): ?PaymentMethod
    {
        if ($tender->payment_method_id !== null) {
            $byId = PaymentMethod::query()->find($tender->payment_method_id);

            if ($byId !== null) {
                return $byId;
            }
        }

        $key = PaymentMethodKey::tryFrom($tender->method);

        return $key === null ? null : PaymentMethod::query()->where('key', $key)->first();
    }
}
