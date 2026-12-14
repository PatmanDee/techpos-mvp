<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * How an exchange settles (RET-04): the credit the returned goods put on the
 * new sale, what the customer still pays and what is paid back to them.
 */
final readonly class ExchangeSplit
{
    public function __construct(
        public Money $credit,
        public Money $toPay,
        public Money $toPayBack,
    ) {}
}
