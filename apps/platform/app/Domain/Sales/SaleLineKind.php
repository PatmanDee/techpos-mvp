<?php

namespace App\Domain\Sales;

/**
 * What a sale line is (ADR 0025). Older apps send no kind: their lines are
 * items, custom amounts or method surcharges that took no cart discount.
 */
enum SaleLineKind: string
{
    /** A variant or pack from the catalogue. */
    case Item = 'item';

    /** A custom amount keyed at the till ("+ Amount", POS-06). */
    case Custom = 'custom';

    /** A payment-method surcharge (CUR-09): standard-rated and tax-inclusive. */
    case Surcharge = 'surcharge';

    /** A payment-method discount (CUR-09): negative and tax-inclusive. */
    case MethodDiscount = 'method_discount';

    /**
     * A method surcharge or discount: it may be negative and takes no line
     * or cart discount (ADR 0009).
     */
    public function isAdjustment(): bool
    {
        return $this === self::Surcharge || $this === self::MethodDiscount;
    }
}
