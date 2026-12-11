<?php

namespace App\Domain\Money\Refund;

/**
 * Why a refund of chosen quantities cannot be worked out (ADR 0026).
 */
enum RefundProblem: string
{
    /** More of a line than is left after earlier refunds. */
    case OverRefunded = 'over_refunded';

    /** Nothing picked, or a quantity of zero or less. */
    case InvalidQuantity = 'invalid_quantity';

    /** A line the sale does not have, or a surcharge or method discount picked on its own. */
    case UnknownLine = 'unknown_line';
}
