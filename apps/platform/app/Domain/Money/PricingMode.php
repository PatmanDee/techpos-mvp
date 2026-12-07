<?php

namespace App\Domain\Money;

/**
 * CUR-04: how a business prices in its other currencies. In both modes a
 * price typed for a currency is used as typed (ADR 0018); the mode decides
 * what happens without one.
 */
enum PricingMode: string
{
    /** (a) Only typed prices: without one, the item is not sold in that currency. */
    case Fixed = 'fixed';

    /** (b) Worked out from the base-currency price at the shop rate. */
    case Derived = 'derived';
}
