<?php

namespace App\Domain\Stock;

/**
 * Why an entry a till uploaded does not count (ADR 0029 part 4b, ADR 0006).
 * The entry is stored as the till made it, with this flag set on insert,
 * and the count ignores it (StockCountReport reads unflagged entries only).
 * Entries made in the back office are never flagged: they are refused
 * instead, while the person is there to fix them.
 */
enum CountEntryFlag: string
{
    /** The count was posted before the entry arrived. */
    case Late = 'late';

    /** The count was cancelled. */
    case Cancelled = 'cancelled';

    /** The count has not started; a till never sees a draft, so a defect. */
    case NotStarted = 'not_started';

    /** A recount moved the item on to a later round (CNT-07). */
    case OldRound = 'old_round';

    /** A round the item has not reached; a defect. */
    case UnknownRound = 'unknown_round';

    /** The count is another shop's than the till's. */
    case OtherShop = 'other_shop';

    /** Not on the count, and not an active item of the business. */
    case UnknownItem = 'unknown_item';

    /** Not on the count, and it keeps no stock (a service). */
    case NotTracked = 'not_tracked';

    /** Not on the count, and another open count in the shop holds it. */
    case OtherCount = 'other_count';

    /** A fraction of an item sold each. */
    case InvalidQuantity = 'invalid_quantity';

    /** It would take the round's total below zero. */
    case BelowZero = 'below_zero';
}
