<?php

namespace App\Domain\Money\Refund;

use App\Domain\Money\Rounding;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Money\Money;

/**
 * Refunds against a stored sale (RET-01, RET-06, ADR 0026). Mirrored by
 * `refundLines` and `refundWithinLimit` in @pos/core, both checked against
 * test-vectors/refunds.json and refund-limits.json.
 */
final class Refund
{
    /**
     * What a refund of chosen quantities gives back.
     *
     * Each line's total and VAT are shared by cumulative quantity: the
     * refund gives back share(refunded before + now) - share(refunded
     * before), each share rounded half up once. Partial refunds therefore
     * add up to the line exactly, and the last one takes what is left.
     *
     * Surcharge and method-discount lines are never picked. They come back
     * in proportion to the goods refunded, by the same cumulative rule on
     * the goods' totals, so a full refund returns exactly what was paid.
     * When the goods cost nothing, they come back with the last of them.
     *
     * @param  list<RefundableLine>  $lines  The sale's lines, in its order.
     * @param  array<string, string>  $refunded  Quantities refunded before, by line id.
     * @param  array<string, string>  $refund  Quantities to refund now, by line id.
     *
     * @throws RefundRefused
     */
    public static function lines(string $currency, array $lines, array $refunded, array $refund): RefundTotals
    {
        if ($refund === []) {
            throw new RefundRefused(RefundProblem::InvalidQuantity, 'Pick at least one line to refund.');
        }

        $byId = [];

        foreach ($lines as $line) {
            $byId[$line->id] = $line;
        }

        /** @var array<string, BigDecimal> $now */
        $now = [];

        foreach ($refund as $id => $quantity) {
            $line = $byId[$id] ?? null;

            if ($line === null || $line->adjustment) {
                throw new RefundRefused(RefundProblem::UnknownLine, "[{$id}] is not a line that can be refunded.");
            }

            $quantity = BigDecimal::of($quantity);

            if (! $quantity->isPositive()) {
                throw new RefundRefused(RefundProblem::InvalidQuantity, 'A refunded quantity must be more than zero.');
            }

            if (self::before($refunded, $id)->plus($quantity)->isGreaterThan($line->quantity)) {
                throw new RefundRefused(RefundProblem::OverRefunded, "More of [{$id}] than is left to refund.");
            }

            $now[$id] = $quantity;
        }

        $goods = Money::zero($currency);
        $goodsBefore = Money::zero($currency);
        $goodsAfter = Money::zero($currency);
        $allBack = true;

        foreach ($lines as $line) {
            if ($line->adjustment) {
                continue;
            }

            $before = self::before($refunded, $line->id);
            $after = $before->plus($now[$line->id] ?? BigDecimal::zero());
            $goods = $goods->plus($line->total);
            $goodsBefore = $goodsBefore->plus(self::share($line->total, $before, $line->quantity));
            $goodsAfter = $goodsAfter->plus(self::share($line->total, $after, $line->quantity));
            $allBack = $allBack && $after->isEqualTo($line->quantity);
        }

        $result = [];

        foreach ($lines as $line) {
            if (! $line->adjustment) {
                $quantity = $now[$line->id] ?? null;

                if ($quantity !== null) {
                    $before = self::before($refunded, $line->id);
                    $result[] = self::part($line, $quantity, $before, $before->plus($quantity), $line->quantity);
                }

                continue;
            }

            $part = $goods->isZero()
                ? self::part($line, BigDecimal::zero(), BigDecimal::zero(), $allBack ? BigDecimal::one() : BigDecimal::zero(), BigDecimal::one())
                : self::part(
                    $line,
                    BigDecimal::zero(),
                    $goodsBefore->getMinorAmount(),
                    $goodsAfter->getMinorAmount(),
                    $goods->getMinorAmount(),
                );

            if (! $part->total->isZero() || ! $part->tax->isZero()) {
                $result[] = $part;
            }
        }

        $total = Money::zero($currency);
        $tax = Money::zero($currency);

        foreach ($result as $part) {
            $total = $total->plus($part->total);
            $tax = $tax->plus($part->tax);
        }

        return new RefundTotals($result, $total, $tax);
    }

    /**
     * Whether a refund is within a role's limit (RET-06, EMP-05). The limit
     * is in the base currency; the refund is taken there at the sale's
     * stored rate (sale currency per base unit) and compared exactly. No
     * limit means any amount.
     */
    public static function withinLimit(Money $refund, BigDecimal|string $rate, ?Money $limit): bool
    {
        if ($limit === null) {
            return true;
        }

        $inBase = Rounding::exact($refund)->dividedBy(BigDecimal::of($rate));

        return ! $inBase->isGreaterThan(Rounding::exact($limit));
    }

    /**
     * @param  array<string, string>  $refunded
     */
    private static function before(array $refunded, string $id): BigDecimal
    {
        return BigDecimal::of($refunded[$id] ?? '0');
    }

    private static function part(RefundableLine $line, BigDecimal $quantity, BigDecimal $before, BigDecimal $after, BigDecimal $of): RefundedLine
    {
        return new RefundedLine(
            $line->id,
            $quantity->strippedOfTrailingZeros(),
            self::share($line->total, $after, $of)->minus(self::share($line->total, $before, $of)),
            self::share($line->tax, $after, $of)->minus(self::share($line->tax, $before, $of)),
        );
    }

    /**
     * amount x (part / whole), rounded half up once. Nothing of nothing.
     */
    private static function share(Money $amount, BigDecimal $part, BigDecimal $whole): Money
    {
        if ($part->isZero()) {
            return Money::zero($amount->getCurrency());
        }

        return Rounding::toMinor(
            Rounding::exact($amount)->multipliedBy(BigRational::of($part)->dividedBy($whole)),
            $amount->getCurrency(),
        );
    }
}
