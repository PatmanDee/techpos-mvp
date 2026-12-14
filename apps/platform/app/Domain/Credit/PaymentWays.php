<?php

namespace App\Domain\Credit;

use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentMethodKey;

/**
 * CRD-03, ADR 0033: the ways a customer may pay against their account: the
 * business's enabled methods, never the account or store credit themselves.
 * Keyed by the method's key, or its id for the business's own methods.
 */
final class PaymentWays
{
    /**
     * @return array<string, PaymentMethod>
     */
    public static function all(): array
    {
        $methods = [];

        foreach (PaymentMethod::query()->where('enabled', true)->whereNull('archived_at')->orderBy('position')->get() as $method) {
            if ($method->key === PaymentMethodKey::Account || $method->key === PaymentMethodKey::StoreCredit) {
                continue;
            }

            $methods[$method->key->value ?? $method->id] = $method;
        }

        return $methods;
    }
}
