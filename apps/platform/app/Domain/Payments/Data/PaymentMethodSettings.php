<?php

namespace App\Domain\Payments\Data;

/**
 * What a person sets on a payment method (ADR 0019). The name counts only
 * for the business's own methods.
 */
final readonly class PaymentMethodSettings
{
    /**
     * @param  list<string>  $currencies
     */
    public function __construct(
        public ?string $name,
        public bool $enabled,
        public array $currencies,
        public bool $needsReference,
        /** ADR 0036: null leaves it as it is. */
        public ?bool $checked = null,
    ) {}
}
