<?php

namespace App\Domain\Money;

use DomainException;

/**
 * A money operation that breaks a business rule (overpaying by EcoCash,
 * giving more change than owed, completing an unpaid sale...). The POS
 * prevents these in the UI; the kernel refuses them regardless.
 */
final class MoneyRuleViolation extends DomainException {}
