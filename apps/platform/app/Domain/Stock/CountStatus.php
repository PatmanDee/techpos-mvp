<?php

namespace App\Domain\Stock;

/**
 * Where a stock count is (ADR 0029). A draft is set up but not counted; a
 * count being counted takes entries; in review a manager sees the
 * differences, asks for recounts and posts it. Posted and cancelled counts
 * never change again.
 */
enum CountStatus: string
{
    case Draft = 'draft';
    case Counting = 'counting';
    case Review = 'review';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    /**
     * Counts in these states hold their items: no other count in the shop
     * may count them at the same time.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Counting, self::Review];
    }

    public function isFinal(): bool
    {
        return $this === self::Posted || $this === self::Cancelled;
    }
}
