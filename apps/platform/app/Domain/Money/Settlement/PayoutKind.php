<?php

namespace App\Domain\Money\Settlement;

/**
 * How money goes back to a customer: change (Cash or Wallet only) or a
 * refund (any of these, RET-02; Exchange only towards an exchange's new sale).
 */
enum PayoutKind: string
{
    case Cash = 'cash';
    case Wallet = 'wallet';
    case Electronic = 'electronic';

    /**
     * A refund put on the new sale of an exchange (RET-04, ADR 0026 part 9):
     * in the refund currency only, exact, never change.
     */
    case Exchange = 'exchange';
}
