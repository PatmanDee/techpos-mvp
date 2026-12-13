<?php

namespace App\Domain\Stock;

/**
 * What a stock count covers (CNT-01, ADR 0029): every item that keeps
 * stock, the items of chosen categories or suppliers or chosen items, or a
 * cycle count of the items longest without a count in the shop.
 */
enum CountKind: string
{
    case Full = 'full';
    case Partial = 'partial';
    case Cycle = 'cycle';
}
