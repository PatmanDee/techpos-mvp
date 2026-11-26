<?php

namespace App\Domain\Money\Settlement;

/**
 * How a customer pays (PAY-01 to PAY-10).
 */
enum TenderKind: string
{
    /** Notes and coins in any enabled currency. The only kind that can produce change. */
    case Cash = 'cash';

    /** EcoCash, OneMoney, Paynow, card terminal, bank transfer, custom methods. */
    case Electronic = 'electronic';

    /** Store credit redemption (PAY-08). */
    case Wallet = 'wallet';

    /** Sale on account in the credit book (PAY-07). */
    case Account = 'account';

    public function mayExceedBalance(): bool
    {
        return $this === self::Cash;
    }
}
