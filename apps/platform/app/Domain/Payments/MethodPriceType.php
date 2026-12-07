<?php

namespace App\Domain\Payments;

/**
 * CUR-09: a price per payment method raises (surcharge) or lowers
 * (discount) the portion of the sale that method pays.
 */
enum MethodPriceType: string
{
    case Surcharge = 'surcharge';
    case Discount = 'discount';
}
