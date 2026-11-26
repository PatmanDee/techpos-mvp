<?php

namespace App\Domain\Money;

/**
 * Direction for rounding to an increment (a cash denomination or a price
 * rounding step).
 *
 * For change given to a customer, Up favours the customer: they never get
 * less than they are owed (ADR 0002 default).
 */
enum RoundingDirection: string
{
    case Up = 'up';
    case Down = 'down';
    case Nearest = 'nearest';
}
