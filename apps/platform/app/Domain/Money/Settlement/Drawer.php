<?php

namespace App\Domain\Money\Settlement;

use Brick\Money\Money;

/**
 * Cash into and out of a till's drawer, per currency (spec 6.9, ADR 0026):
 * the stored cash amounts of a sale, refund or void, never converted.
 */
final class Drawer
{
    /**
     * Net cash per currency: what came in less what went out. A currency
     * whose movements cancel is left out.
     *
     * @param  list<Money>  $in  Cash tendered.
     * @param  list<Money>  $out  Cash given back (change or a refund).
     * @return array<string, Money>
     */
    public static function effects(array $in, array $out): array
    {
        $effects = [];

        foreach ($in as $amount) {
            $code = $amount->getCurrency()->getCurrencyCode();
            $effects[$code] = ($effects[$code] ?? Money::zero($code))->plus($amount);
        }

        foreach ($out as $amount) {
            $code = $amount->getCurrency()->getCurrencyCode();
            $effects[$code] = ($effects[$code] ?? Money::zero($code))->minus($amount);
        }

        return array_filter($effects, fn (Money $effect): bool => ! $effect->isZero());
    }

    /**
     * The same effects the other way: what a void puts back.
     *
     * @param  array<string, Money>  $effects
     * @return array<string, Money>
     */
    public static function reversed(array $effects): array
    {
        return array_map(fn (Money $effect): Money => $effect->negated(), $effects);
    }
}
