<?php

namespace App\Domain\Money\Settlement;

use Brick\Money\Currency;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * The smallest cash denomination the shop handles in each currency
 * (ADR 0002), e.g. USD 1.00 when there are no US coins. Cash change is
 * given in whole multiples of it. Currencies without an entry cannot be
 * given as cash change.
 */
final readonly class CashDenominations
{
    /**
     * @param  array<string, Money>  $smallest
     */
    private function __construct(private array $smallest) {}

    /**
     * @param  array<string, string>  $smallest  Decimal amounts keyed by ISO code, e.g. ['USD' => '1.00'].
     */
    public static function of(array $smallest): self
    {
        $parsed = [];

        foreach ($smallest as $code => $amount) {
            $money = Money::of($amount, $code);

            if (! $money->isPositive()) {
                throw new InvalidArgumentException("The smallest cash denomination for [{$code}] must be positive.");
            }

            $parsed[$money->getCurrency()->getCurrencyCode()] = $money;
        }

        return new self($parsed);
    }

    /**
     * @param  array<string, int>  $smallest  Minor units keyed by ISO code, e.g. ['USD' => 100].
     */
    public static function ofMinor(array $smallest): self
    {
        $decimal = [];

        foreach ($smallest as $code => $minor) {
            $decimal[$code] = (string) Money::ofMinor($minor, $code)->getAmount();
        }

        return self::of($decimal);
    }

    public function smallestFor(Currency|string $currency): ?Money
    {
        $code = $currency instanceof Currency ? $currency->getCurrencyCode() : $currency;

        return $this->smallest[$code] ?? null;
    }

    /**
     * @return array<string, Money>
     */
    public function all(): array
    {
        return $this->smallest;
    }
}
