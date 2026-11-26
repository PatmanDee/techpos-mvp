<?php

namespace App\Domain\Money\Settlement;

/**
 * How money goes back to a customer: change (Cash or Wallet only) or a
 * refund (any of these, RET-02).
 */
enum PayoutKind: string
{
    case Cash = 'cash';
    case Wallet = 'wallet';
    case Electronic = 'electronic';
}
