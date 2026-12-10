<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * Quick-cash buttons on the till's Pay screen (POS-08, ADR 0025). Mirrors
 * quickCash in @pos/core; both pass test-vectors/quick-cash.json.
 */
final class QuickCash
{
    /**
     * The banknotes in use for each currency the till takes, in minor units.
     * Notes are national facts, the same for every shop. A currency not
     * listed gets the exact amount only.
     */
    public const array BANKNOTES = [
        'USD' => [100, 200, 500, 1000, 2000, 5000, 10000],
        'ZWG' => [100, 200, 500, 1000, 2000, 5000, 10000, 20000],
        'ZAR' => [1000, 2000, 5000, 10000, 20000],
    ];

    /** A customer pays with at most this many of one note. */
    private const int MOST_NOTES = 5;

    /** How many notes are used, at least, when enough exist. */
    private const int FEWEST_NOTES = 3;

    /** Buttons after the exact amount. */
    private const int SUGGESTIONS = 3;

    /**
     * The exact amount, then up to three amounts a customer is likely to hand
     * over: the amount rounded up to a whole number of each note that could
     * pay it five or fewer at a time. When fewer than three notes qualify,
     * the next smaller ones are used too, up to three. Amounts are distinct
     * and above the exact one, smallest first.
     *
     * @return list<Money>
     */
    public static function suggestions(Money $amount): array
    {
        if (! $amount->isPositive()) {
            return [];
        }

        $currency = $amount->getCurrency();
        $notes = self::BANKNOTES[$currency->getCurrencyCode()] ?? [];
        sort($notes);

        $due = $amount->getMinorAmount()->toInt();
        $first = count($notes);

        foreach ($notes as $i => $note) {
            if ($note * self::MOST_NOTES >= $due) {
                $first = $i;
                break;
            }
        }

        $used = array_slice($notes, max(0, min($first, count($notes) - self::FEWEST_NOTES)));
        $amounts = [];

        foreach ($used as $note) {
            $rounded = intdiv($due + $note - 1, $note) * $note;

            if ($rounded > $due) {
                $amounts[$rounded] = true;
            }
        }

        $above = array_keys($amounts);
        sort($above);

        return [
            $amount,
            ...array_map(
                fn (int $minor): Money => Money::ofMinor($minor, $currency),
                array_slice($above, 0, self::SUGGESTIONS),
            ),
        ];
    }
}
