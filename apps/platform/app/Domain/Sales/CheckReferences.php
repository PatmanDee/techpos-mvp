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

            if ($this->needsReference($tender->payment_method_id, $tender->method)) {
                $missing[$tender->id] = $tender->method;
            }
        }

        return $missing === [] ? [] : ['tenders' => $missing];
    }

    /**
     * Whether money paid with, or back to, a method needs a reference: the
     * method found by id, else by its built-in key (ADR 0025, ADR 0026).
     */
    public function needsReference(?string $paymentMethodId, ?string $methodKey): bool
    {
        $method = $this->method($paymentMethodId, $methodKey);

        return $method !== null && $method->takesReference() && $method->needs_reference;
    }

    public static function isFilled(?string $reference): bool
    {
        return $reference !== null && trim($reference) !== '';
    }

    private function hasReference(SaleTender $tender): bool
    {
        return self::isFilled($tender->reference);
    }

    private function method(?string $paymentMethodId, ?string $methodKey): ?PaymentMethod
    {
        if ($paymentMethodId !== null) {
            $byId = PaymentMethod::query()->find($paymentMethodId);

            if ($byId !== null) {
                return $byId;
            }
        }

        $key = $methodKey === null ? null : PaymentMethodKey::tryFrom($methodKey);

        return $key === null ? null : PaymentMethod::query()->where('key', $key)->first();
    }
}
