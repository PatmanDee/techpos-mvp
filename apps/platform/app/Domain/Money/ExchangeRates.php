<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Money\Currency;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A business's exchange rates at one moment (CUR-02, ADR 0002).
 *
 * Each rate is "units of that currency per 1 unit of the base currency"
 * (1 USD = 40 ZWG is stored as 40), up to 6 decimal places, matching the
 * numeric(18,6) column. Any number of currencies may be enabled.
 */
final readonly class ExchangeRates
{
    public const int RATE_SCALE = 6;

    /**
     * @param  array<string, BigDecimal>  $perBase  Keyed by ISO code, excluding the base.
     */
    private function __construct(
        public Currency $base,
        private array $perBase,
    ) {}

    /**
     * @param  array<string, string|BigDecimal>  $rates  Units per 1 base unit, keyed by ISO code.
     */
    public static function of(string $base, array $rates): self
    {
        $baseCurrency = Currency::of($base);
        $perBase = [];

        foreach ($rates as $code => $rate) {
            $currency = Currency::of($code);
            $rate = self::validRate($rate, $currency->getCurrencyCode());

            if ($currency->isEqualTo($baseCurrency)) {
                if (! $rate->isEqualTo(1)) {
                    throw new InvalidArgumentException("The base currency [{$base}] must have rate 1.");
                }

                continue;
            }

            $perBase[$currency->getCurrencyCode()] = $rate;
        }

        return new self($baseCurrency, $perBase);
    }

    public function rateFor(Currency|string $currency): BigDecimal
    {
        $code = $currency instanceof Currency ? $currency->getCurrencyCode() : $currency;

        if ($code === $this->base->getCurrencyCode()) {
            return BigDecimal::one();
        }

        return $this->perBase[$code]
            ?? throw new InvalidArgumentException("No exchange rate for [{$code}]: the currency is not enabled.");
    }

    public function supports(Currency|string $currency): bool
    {
        $code = $currency instanceof Currency ? $currency->getCurrencyCode() : $currency;

        return $code === $this->base->getCurrencyCode() || isset($this->perBase[$code]);
    }

    /**
     * The exact value of an amount in another currency, before rounding.
     */
    public function exactIn(Money $money, Currency|string $to): BigRational
    {
        return Rounding::exact($money)
            ->multipliedBy($this->rateFor($to))
            ->dividedBy($this->rateFor($money->getCurrency()));
    }

    /**
     * Converts through the base currency at full precision and rounds once,
     * half up, to the target's minor unit.
     */
    public function convert(Money $money, Currency|string $to): Money
    {
        return Rounding::toMinor($this->exactIn($money, $to), $to);
    }

    /**
     * Rates for a refund: keep the rates stored on the original sale, and use
     * today's rates only for currencies the sale did not involve.
     */
    public function withFallback(self $current): self
    {
        if (! $current->base->isEqualTo($this->base)) {
            throw new InvalidArgumentException('Rate tables must share the same base currency.');
        }

        return new self($this->base, $this->perBase + $current->perBase);
    }

    /**
     * @return array<string, BigDecimal> Every non-base rate, keyed by ISO code.
     */
    public function all(): array
    {
        return $this->perBase;
    }

    private static function validRate(string|BigDecimal $rate, string $code): BigDecimal
    {
        try {
            $rate = BigDecimal::of($rate);
        } catch (MathException) {
            throw new InvalidArgumentException("Invalid exchange rate for [{$code}].");
        }

        if (! $rate->isPositive() || $rate->strippedOfTrailingZeros()->getScale() > self::RATE_SCALE) {
            throw new InvalidArgumentException("The exchange rate for [{$code}] must be positive with at most 6 decimal places.");
        }

        return $rate;
    }
}
