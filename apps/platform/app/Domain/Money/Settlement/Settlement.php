<?php

namespace App\Domain\Money\Settlement;

use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Payments\FeeRule;
use App\Domain\Money\Payments\PaymentFee;
use App\Domain\Money\Rounding;
use App\Domain\Money\RoundingDirection;
use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * Paying for one sale (POS-08, CUR-06 to CUR-09, PAY-01 to PAY-12, ADR 0002).
 *
 * The sale is priced in one transaction currency. Tenders may be in any
 * enabled currency and kind; each is converted at the shop rate and stores
 * that rate. Only cash may overpay; the excess is change, given through a
 * Payout in any mix of currencies or credited to the wallet.
 */
final class Settlement
{
    /** @var list<Tender> */
    private array $tenders = [];

    /** @var list<Surcharge> */
    private array $surcharges = [];

    private ?Payout $change = null;

    public function __construct(
        private readonly Money $due,
        private readonly ExchangeRates $rates,
        private readonly CashDenominations $cash,
        private readonly RoundingDirection $changeRounding = RoundingDirection::Up,
    ) {
        if ($due->isNegative()) {
            throw new MoneyRuleViolation('A sale total cannot be negative; refunds are separate.');
        }

        if (! $rates->supports($due->getCurrency())) {
            throw new MoneyRuleViolation("[{$due->getCurrency()}] is not an enabled currency.");
        }
    }

    /**
     * The amount to pay: cart total plus method surcharges.
     */
    public function total(): Money
    {
        return array_reduce(
            $this->surcharges,
            fn (Money $total, Surcharge $s): Money => $total->plus($s->amount),
            $this->due,
        );
    }

    public function remaining(): Money
    {
        $left = $this->total()->minus($this->paid());

        return $left->isPositive() ? $left : Money::zero($this->currency());
    }

    /**
     * The balance in another enabled currency, rounded up to its minor unit
     * so that paying it always settles the balance (CUR-06, CUR-07). With a
     * method surcharge (in the sale currency), the balance includes it.
     */
    public function remainingIn(Currency|string $currency, ?Money $surcharge = null): Money
    {
        if ($surcharge !== null && ! $surcharge->getCurrency()->isEqualTo($this->currency())) {
            throw new MoneyRuleViolation('A method surcharge must be in the sale currency.');
        }

        return Rounding::toIncrement(
            $this->rates->exactIn($this->remaining()->plus($surcharge ?? Money::zero($this->currency())), $currency),
            Money::ofMinor(1, $currency),
            RoundingDirection::Up,
        );
    }

    public function changeDue(): Money
    {
        $over = $this->paid()->minus($this->total());

        return $over->isPositive() ? $over : Money::zero($this->currency());
    }

    public function changeOutstanding(): Money
    {
        return $this->change?->outstanding() ?? $this->changeDue();
    }

    /**
     * Adds a tender. $surcharge is the method price adjustment for the portion
     * this tender pays (see MethodPrice); $fee applies to non-cash tenders.
     */
    public function pay(TenderKind $kind, string $method, Money $amount, ?Money $surcharge = null, ?FeeRule $fee = null): Tender
    {
        if ($this->change !== null || ! $this->remaining()->isPositive()) {
            throw new MoneyRuleViolation('The sale is already paid.');
        }

        if (! $amount->isPositive()) {
            throw new MoneyRuleViolation('A tender must be a positive amount.');
        }

        if (! $this->rates->supports($amount->getCurrency())) {
            throw new MoneyRuleViolation("[{$amount->getCurrency()}] is not an enabled currency.");
        }

        if ($surcharge !== null && ! $surcharge->getCurrency()->isEqualTo($this->currency())) {
            throw new MoneyRuleViolation('A method surcharge must be in the sale currency.');
        }

        if ($fee !== null && $kind === TenderKind::Cash) {
            throw new MoneyRuleViolation('Payment fees apply to non-cash tenders only.');
        }

        if ($kind === TenderKind::Exchange) {
            self::assertExchange($amount, $this->currency(), $fee);
        }

        $inSaleCurrency = $this->rates->convert($amount, $this->currency());
        $remaining = $this->remaining()->plus($surcharge ?? Money::zero($this->currency()));

        if (! $kind->mayExceedBalance() && $inSaleCurrency->isGreaterThan($remaining)) {
            throw new MoneyRuleViolation("A {$kind->value} tender cannot exceed the balance of {$remaining}.");
        }

        if ($surcharge !== null && ! $surcharge->isZero()) {
            $this->surcharges[] = new Surcharge($method, $surcharge);
        }

        return $this->tenders[] = new Tender(
            kind: $kind,
            method: $method,
            amount: $amount,
            rate: $this->rates->rateFor($amount->getCurrency()),
            inSaleCurrency: $inSaleCurrency,
            fee: $fee === null ? null : PaymentFee::for($amount, $fee),
        );
    }

    public function suggestChange(Currency|string $currency): Money
    {
        return $this->payout()->suggest($currency);
    }

    /**
     * Gives change as cash in any enabled currency with cash configured, or
     * as store credit (WAL-02). Never electronically.
     */
    public function giveChange(PayoutKind $kind, Money $amount, ?string $method = null): PayoutPart
    {
        if ($kind === PayoutKind::Electronic || $kind === PayoutKind::Exchange) {
            throw new MoneyRuleViolation('Change is given in cash or to the wallet only.');
        }

        return $this->payout()->give($kind, $amount, $method);
    }

    public function complete(): CompletedSettlement
    {
        if ($this->remaining()->isPositive()) {
            throw new MoneyRuleViolation("{$this->remaining()} is still to be paid.");
        }

        $change = $this->changeDue()->isPositive() ? $this->payout()->complete() : null;

        return new CompletedSettlement(
            total: $this->total(),
            tenders: $this->tenders,
            surcharges: $this->surcharges,
            change: $change === null ? [] : $change->parts,
            rounding: $change === null ? Money::zero($this->currency()) : $change->rounding,
        );
    }

    /**
     * RET-04: an exchange credit is the refund's own amount, unconverted.
     */
    private static function assertExchange(Money $amount, Currency $currency, ?FeeRule $fee): void
    {
        if (! $amount->getCurrency()->isEqualTo($currency)) {
            throw new MoneyRuleViolation('An exchange credit must be in the sale currency.');
        }

        if ($fee !== null) {
            throw new MoneyRuleViolation('An exchange credit carries no fee.');
        }
    }

    private function payout(): Payout
    {
        if ($this->remaining()->isPositive()) {
            throw new MoneyRuleViolation('Change is given only once the sale is fully paid.');
        }

        return $this->change ??= new Payout($this->changeDue(), $this->rates, $this->cash, $this->changeRounding);
    }

    private function paid(): Money
    {
        return array_reduce(
            $this->tenders,
            fn (Money $paid, Tender $t): Money => $paid->plus($t->inSaleCurrency),
            Money::zero($this->currency()),
        );
    }

    private function currency(): Currency
    {
        return $this->due->getCurrency();
    }
}
