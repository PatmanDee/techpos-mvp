<?php

namespace App\Domain\Messaging;

use App\Domain\Messaging\Models\BusinessMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * NOT-05: messages per month (Harare), by kind and way, newest first, for
 * the business in context. Read from the log, never kept as a counter.
 */
final class MessageUsage
{
    private const string ZONE = 'Africa/Harare';

    /**
     * @return list<array{month: string, kind: string, channel: string, count: int}>
     */
    public static function months(int $months = 12): array
    {
        $from = CarbonImmutable::now(self::ZONE)->startOfMonth()->subMonths($months - 1);
        $month = "to_char(occurred_at AT TIME ZONE '".self::ZONE."', 'YYYY-MM')";

        $rows = BusinessMessage::query()
            ->where('occurred_at', '>=', $from)
            ->select([DB::raw("{$month} as month"), 'kind', 'channel', DB::raw('count(*) as count')])
            ->groupByRaw("{$month}, kind, channel")
            ->orderByRaw("{$month} desc, kind, channel")
            ->toBase()
            ->get();

        $usage = [];

        foreach ($rows as $row) {
            /** @var object{month: string, kind: string, channel: string, count: int|string} $row */
            $usage[] = [
                'month' => $row->month,
                'kind' => $row->kind,
                'channel' => $row->channel,
                'count' => (int) $row->count,
            ];
        }

        return $usage;
    }

    public static function thisMonth(): int
    {
        return BusinessMessage::query()
            ->where('occurred_at', '>=', CarbonImmutable::now(self::ZONE)->startOfMonth())
            ->count();
    }
}
