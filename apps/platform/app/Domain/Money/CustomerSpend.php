<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Money\Money;

/**
 * What a customer spent (CUS-03, ADR 0031): their sales, less what was
 * refunded, in the base currency and in each currency they paid in.
 * Mirrored by `customerSpend` in @pos/core and checked against
 * test-vectors/customer-spend.json.
 *
 * Each amount comes with the rate stored with it (units of its currency
 * per 1 base unit, as on the sale): stored rates are never recomputed. The
 * base total is the exact sum of every amount at its own rate, rounded
 * once, half up; the per-currency nets are exact. A refund is a negative
 * amount at its sale's rate.
 */
final readonly class CustomerSpend
{
    /**
     * @param  list<Money>  $perCurrency  By currency code.
     */
    private function __construct(public Money $inBase, public array $perCurrency) {}

    /**
     * @param  iterable<array{0: Money, 1: string|BigDecimal}>  $amounts  Each amount and its stored rate.
     */
    public static function of(iterable $amounts, string $base): self
    {
        $exact = BigRational::zero();
        /** @var array<string, Money> $nets */
        $nets = [];

        foreach ($amounts as [$amount, $rate]) {
            $currency = $amount->getCurrency()->getCurrencyCode();
            $rate = self::rate($rate);

            if ($currency === $base && ! $rate->isEqualTo(1)) {
                throw new MoneyRuleViolation('The base currency is always at rate 1.');
            }

            $exact = $exact->plus(Rounding::exact($amount)->dividedBy($rate));
            $nets[$currency] = isset($nets[$currency]) ? $nets[$currency]->plus($amount) : $amount;
        }

        ksort($nets, SORT_STRING);

        return new self(Rounding::toMinor($exact, $base), array_values($nets));
    }

    private static function rate(string|BigDecimal $rate): BigDecimal
    {
        try {
            $value = BigDecimal::of($rate);
        } catch (MathException) {
            throw new MoneyRuleViolation('A stored rate must be a decimal number.');
        }

        if (! $value->isPositive()) {
            throw new MoneyRuleViolation('A stored rate must be above zero.');
        }

        return $value;
    }
}
