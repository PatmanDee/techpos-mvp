<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * Simple profit for a period (EXP-03, ADR 0035), in the base currency:
 * sales less VAT, less refunds, the cost of the goods sold, payment fees,
 * expenses and stock losses. PHP only, because costs never reach a till
 * (test-vectors/simple-profit.json).
 *
 * - Every figure is the exact sum of its amounts at their stored rates or
 *   costs, rounded once (CustomerSpend, StockValue). The profit is worked
 *   out from the rounded figures, so what the page shows adds up.
 * - An unknown cost is never taken as zero: sales of goods whose cost is
 *   not known, net of their refunds, are left out (`leftOut`), and
 *   `coveredPercent` says what share of the sales the profit covers,
 *   rounded down, so it is 100 only when nothing is left out. Null with no
 *   sales.
 */
final readonly class SimpleProfit
{
    private function __construct(
        public Money $sales,
        public Money $refunds,
        public Money $leftOut,
        public Money $costOfGoods,
        public Money $fees,
        public Money $expenses,
        public Money $stockLosses,
        public Money $profit,
        public ?int $coveredPercent,
    ) {}

    /**
     * Amounts come with their stored rate, stock movements (below zero out
     * of stock, above zero back in) with their unit cost in the base.
     *
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $sales  Less VAT.
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $refunds  Less VAT, above zero.
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $uncostedSales  The part of the sales whose cost is not known.
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $uncostedRefunds  The part of the refunds whose cost is not known.
     * @param  iterable<array{0: string|BigDecimal, 1: Money}>  $goods  Goods sold and returned.
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $fees
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $expenses  A reversal is below zero.
     * @param  iterable<array{0: string|BigDecimal, 1: Money}>  $losses  Stock lost and found.
     */
    public static function of(
        string $base,
        iterable $sales,
        iterable $refunds,
        iterable $uncostedSales,
        iterable $uncostedRefunds,
        iterable $goods,
        iterable $fees,
        iterable $expenses,
        iterable $losses,
    ): self {
        $sold = self::sum($sales, $base);
        $refunded = self::sum($refunds, $base);
        $uncosted = self::sum($uncostedSales, $base);
        $leftOut = $uncosted->minus(self::sum($uncostedRefunds, $base));
        $costOfGoods = StockValue::total($goods, $base)->negated();
        $feeTotal = self::sum($fees, $base);
        $expenseTotal = self::sum($expenses, $base);
        $stockLosses = StockValue::total($losses, $base)->negated();

        return new self(
            sales: $sold,
            refunds: $refunded,
            leftOut: $leftOut,
            costOfGoods: $costOfGoods,
            fees: $feeTotal,
            expenses: $expenseTotal,
            stockLosses: $stockLosses,
            profit: $sold->minus($refunded)->minus($leftOut)->minus($costOfGoods)->minus($feeTotal)->minus($expenseTotal)->minus($stockLosses),
            coveredPercent: self::covered($sold, $uncosted),
        );
    }

    /**
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $amounts
     */
    private static function sum(iterable $amounts, string $base): Money
    {
        return CustomerSpend::of($amounts, $base)->inBase;
    }

    private static function covered(Money $sales, Money $uncosted): ?int
    {
        if (! $sales->isPositive()) {
            return null;
        }

        $percent = BigDecimal::of($sales->minus($uncosted)->getMinorAmount())
            ->multipliedBy(100)
            ->dividedBy($sales->getMinorAmount(), 0, RoundingMode::Floor)
            ->toBigInteger();

        return BigInteger::min(100, BigInteger::max(0, $percent))->toInt();
    }
}
