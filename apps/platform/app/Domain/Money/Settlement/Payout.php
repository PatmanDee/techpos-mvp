<?php

namespace App\Domain\Money\Settlement;

use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Rounding;
use App\Domain\Money\RoundingDirection;
use Brick\Math\BigRational;
use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * Paying money back to a customer, in any mix of enabled currencies and
 * kinds: change at the end of a sale, or a refund (CUR-08, RET-02, RET-03).
 *
 * Cash parts are whole multiples of the currency's smallest denomination,
 * rounded in the configured direction (Up favours the customer). Whatever
 * the parts do not settle exactly becomes the rounding line:
 * rounding = owed - sum(parts converted). Negative means the customer got
 * more; positive means the shop kept a remainder smaller than its smallest
 * coin (only allowed when rounding Down or Nearest).
 */
final class Payout
{
    /** @var list<PayoutPart> */
    private array $parts = [];

    public function __construct(
        private readonly Money $owed,
        private readonly ExchangeRates $rates,
        private readonly CashDenominations $cash,
        private readonly RoundingDirection $direction = RoundingDirection::Up,
    ) {
        if ($owed->isNegative()) {
            throw new MoneyRuleViolation('The amount owed to a customer cannot be negative.');
        }
    }

    /**
     * Still owed, in the sale currency. Negative once the parts exceed it.
     */
    public function outstanding(): Money
    {
        return array_reduce(
            $this->parts,
            fn (Money $left, PayoutPart $part): Money => $left->minus($part->inSaleCurrency),
            $this->owed,
        );
    }

    /**
     * What to give in one currency to settle the rest: converted exactly, then
     * rounded to the smallest cash denomination (or the minor unit if the
     * currency has no cash) in the configured direction.
     */
    public function suggest(Currency|string $currency): Money
    {
        $currency = is_string($currency) ? Currency::of($currency) : $currency;
        $outstanding = $this->outstanding();

        if (! $outstanding->isPositive()) {
            return Money::zero($currency);
        }

        return Rounding::toIncrement(
            $this->rates->exactIn($outstanding, $currency),
            $this->cash->smallestFor($currency) ?? Money::ofMinor(1, $currency),
            $this->direction,
        );
    }

    public function give(PayoutKind $kind, Money $amount, ?string $method = null): PayoutPart
    {
        if (! $amount->isPositive()) {
            throw new MoneyRuleViolation('A payout must be a positive amount.');
        }

        if (! $this->rates->supports($amount->getCurrency())) {
            throw new MoneyRuleViolation("[{$amount->getCurrency()}] is not an enabled currency.");
        }

        if (! $this->outstanding()->isPositive()) {
            throw new MoneyRuleViolation('Nothing more is owed to the customer.');
        }

        if ($kind === PayoutKind::Electronic && ($method === null || $method === '')) {
            throw new MoneyRuleViolation('An electronic refund needs the method it is paid to.');
        }

        if ($kind === PayoutKind::Exchange && ! $amount->getCurrency()->isEqualTo($this->owed->getCurrency())) {
            throw new MoneyRuleViolation('An exchange credit must be in the sale currency.');
        }

        $inSaleCurrency = $this->rates->convert($amount, $this->owed->getCurrency());

        if ($kind === PayoutKind::Cash) {
            $this->assertValidCash($amount);
        } elseif ($inSaleCurrency->isGreaterThan($this->outstanding())) {
            throw new MoneyRuleViolation('A wallet, electronic or exchange payout cannot exceed what is owed.');
        }

        return $this->parts[] = new PayoutPart(
            kind: $kind,
            method: $method,
            amount: $amount,
            rate: $this->rates->rateFor($amount->getCurrency()),
            inSaleCurrency: $inSaleCurrency,
        );
    }

    public function complete(): CompletedPayout
    {
        $outstanding = $this->outstanding();

        if ($outstanding->isPositive() && ! $this->mayKeep($outstanding)) {
            throw new MoneyRuleViolation("The customer is still owed {$outstanding}.");
        }

        return new CompletedPayout($this->owed, $this->parts, $outstanding);
    }

    private function assertValidCash(Money $amount): void
    {
        $smallest = $this->cash->smallestFor($amount->getCurrency());

        if ($smallest === null) {
            throw new MoneyRuleViolation("No cash is handled in [{$amount->getCurrency()}].");
        }

        if (! $amount->getMinorAmount()->toBigInteger()->mod($smallest->getMinorAmount()->toBigInteger())->isZero()) {
            throw new MoneyRuleViolation("Cash in [{$amount->getCurrency()}] must be a multiple of {$smallest}.");
        }

        $most = Rounding::toIncrement(
            $this->rates->exactIn($this->outstanding(), $amount->getCurrency()),
            $smallest,
            RoundingDirection::Up,
        );

        if ($amount->isGreaterThan($most)) {
            throw new MoneyRuleViolation("At most {$most} is owed.");
        }
    }

    /**
     * With Down or Nearest rounding, the shop may keep a remainder smaller
     * than its smallest coin in any currency. With Up, never.
     */
    private function mayKeep(Money $outstanding): bool
    {
        if ($this->direction === RoundingDirection::Up) {
            return false;
        }

        $smallestCoin = null;

        foreach ($this->cash->all() as $denomination) {
            if (! $this->rates->supports($denomination->getCurrency())) {
                continue;
            }

            $value = $this->rates->exactIn($denomination, $this->owed->getCurrency());
            $smallestCoin = $smallestCoin === null ? $value : BigRational::min($smallestCoin, $value);
        }

        return $smallestCoin !== null && Rounding::exact($outstanding)->isLessThan($smallestCoin);
    }
}
