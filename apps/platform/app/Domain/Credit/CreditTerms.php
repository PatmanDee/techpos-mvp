<?php

namespace App\Domain\Credit;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * CRD-01, ADR 0033: what a customer with credit may owe, in the account
 * currency, and how many days they have to pay.
 */
final readonly class CreditTerms
{
    public function __construct(public Money $limit, public int $days)
    {
        if ($limit->isNegative()) {
            throw new InvalidArgumentException('A credit limit cannot be below zero.');
        }

        if ($days < 0 || $days > 365) {
            throw new InvalidArgumentException('Days to pay are between 0 and 365.');
        }
    }

    public function currency(): string
    {
        return $this->limit->getCurrency()->getCurrencyCode();
    }
}
