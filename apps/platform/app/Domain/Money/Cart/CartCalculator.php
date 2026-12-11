<?php

namespace App\Domain\Money\Cart;

use App\Domain\Money\Allocation;
use App\Domain\Money\Rounding;
use App\Domain\Money\Tax;
use Brick\Money\Currency;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Computes cart totals (POS-04, POS-05, TAX-01 to TAX-04, ADR 0002):
 *
 * 1. Line gross = unit price x quantity, rounded half up.
 * 2. Line discount, then the cart discount allocated across the item lines
 *    in proportion to their discounted amounts (largest remainder).
 *    Adjustment lines (method surcharges and discounts) take no share.
 * 3. Tax per tax category on the category total (inclusive: extracted;
 *    exclusive: added), allocated back to the category's lines.
 */
final class CartCalculator
{
    /**
     * @param  list<CartLine>  $lines
     */
    public static function calculate(
        Currency|string $currency,
        array $lines,
        bool $pricesIncludeTax,
        bool $taxEnabled = true,
        ?Discount $cartDiscount = null,
    ): CartTotals {
        $currency = is_string($currency) ? Currency::of($currency) : $currency;
        $zero = Money::zero($currency);

        $gross = [];
        $lineDiscount = [];
        $afterLineDiscount = [];

        foreach ($lines as $i => $line) {
            if (! $line->unitPrice->getCurrency()->isEqualTo($currency)) {
                throw new InvalidArgumentException("Line [{$line->id}] is not priced in the sale currency.");
            }

            $gross[$i] = Rounding::toMinor(Rounding::exact($line->unitPrice)->multipliedBy($line->quantity), $currency);
            $lineDiscount[$i] = $line->discount?->amountOf($gross[$i]) ?? $zero;
            $afterLineDiscount[$i] = $gross[$i]->minus($lineDiscount[$i]);
        }

        $items = array_filter($afterLineDiscount, fn (int $i): bool => ! $lines[$i]->adjustment, ARRAY_FILTER_USE_KEY);
        $cartShares = self::cartDiscountShares($items, $cartDiscount, $zero) + array_map(fn (): Money => $zero, $afterLineDiscount);

        $amount = [];
        foreach ($afterLineDiscount as $i => $value) {
            $amount[$i] = $value->minus($cartShares[$i]);
        }

        [$tax, $taxByCategory] = $taxEnabled
            ? self::taxes($lines, $amount, $pricesIncludeTax, $zero)
            : [array_fill(0, count($lines), $zero), []];

        $results = [];
        $totals = ['subtotal' => $zero, 'discount' => $zero, 'tax' => $zero, 'total' => $zero];

        foreach ($lines as $i => $line) {
            $inclusive = $line->priceIncludesTax ?? $pricesIncludeTax;
            $total = $inclusive || ! $taxEnabled ? $amount[$i] : $amount[$i]->plus($tax[$i]);

            $results[] = new LineTotals(
                id: $line->id,
                gross: $gross[$i],
                lineDiscount: $lineDiscount[$i],
                cartDiscount: $cartShares[$i],
                amount: $amount[$i],
                tax: $tax[$i],
                total: $total,
            );

            $totals['subtotal'] = $totals['subtotal']->plus($gross[$i]);
            $totals['discount'] = $totals['discount']->plus($lineDiscount[$i])->plus($cartShares[$i]);
            $totals['tax'] = $totals['tax']->plus($tax[$i]);
            $totals['total'] = $totals['total']->plus($total);
        }

        return new CartTotals(
            lines: $results,
            subtotal: $totals['subtotal'],
            discountTotal: $totals['discount'],
            taxTotal: $totals['tax'],
            total: $totals['total'],
            taxByCategory: $taxByCategory,
        );
    }

    /**
     * @param  array<int, Money>  $amounts
     * @return array<int, Money>
     */
    private static function cartDiscountShares(array $amounts, ?Discount $discount, Money $zero): array
    {
        if ($discount === null || $amounts === []) {
            return array_map(fn (): Money => $zero, $amounts);
        }

        $base = array_reduce($amounts, fn (Money $sum, Money $m): Money => $sum->plus($m), $zero);
        $shares = Allocation::largestRemainder(
            $discount->amountOf($base),
            // Allocation keeps the order of any keys; array_values satisfies its list type.
            array_map(fn (Money $m) => $m->getMinorAmount(), array_values($amounts)), // @pest-mutate-ignore: UnwrapArrayValues
        );

        return array_combine(array_keys($amounts), $shares);
    }

    /**
     * Tax per (category, inclusive/exclusive) group on the group total,
     * allocated to the group's lines by amount.
     *
     * @param  list<CartLine>  $lines
     * @param  array<int, Money>  $amounts
     * @return array{0: array<int, Money>, 1: array<string, Money>}
     */
    private static function taxes(array $lines, array $amounts, bool $pricesIncludeTax, Money $zero): array
    {
        $groups = [];

        foreach ($lines as $i => $line) {
            $inclusive = $line->priceIncludesTax ?? $pricesIncludeTax;
            $groups[$line->taxCategory->code.'|'.($inclusive ? 'inc' : 'exc')][] = $i;
        }

        $tax = [];
        $byCategory = [];

        foreach ($groups as $key => $indexes) {
            $category = $lines[$indexes[0]]->taxCategory;
            $inclusive = str_ends_with($key, '|inc');

            $groupTotal = array_reduce($indexes, fn (Money $sum, int $i): Money => $sum->plus($amounts[$i]), $zero);
            $groupTax = $inclusive
                ? Tax::includedIn($groupTotal, $category->ratePercent)
                : Tax::addedTo($groupTotal, $category->ratePercent);

            $shares = Allocation::largestRemainder(
                $groupTax,
                array_map(fn (int $i) => $amounts[$i]->getMinorAmount(), $indexes),
            );

            foreach ($indexes as $n => $i) {
                $tax[$i] = $shares[$n];
            }

            $byCategory[$category->code] = ($byCategory[$category->code] ?? $zero)->plus($groupTax);
        }

        return [$tax, $byCategory];
    }
}
