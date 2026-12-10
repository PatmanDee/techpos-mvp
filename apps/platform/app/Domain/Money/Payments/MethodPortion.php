<?php

namespace App\Domain\Money\Payments;

use Brick\Money\Money;

/**
 * What one tender pays towards the balance (the portion, before its method
 * price) and the method price on that portion (CUR-09).
 */
final readonly class MethodPortion
{
    public function __construct(
        public Money $portion,
        public Money $adjustment,
    ) {}
}
