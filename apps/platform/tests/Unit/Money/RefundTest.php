<?php

use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\RoundingDirection;
use App\Domain\Money\Settlement\CashDenominations;
use App\Domain\Money\Settlement\Payout;
use App\Domain\Money\Settlement\PayoutKind;
use Brick\Money\Currency;

/*
| (f) RET-02, RET-03, ADR 0002: a refund of a mixed-currency sale uses the
| rates stored on the original sale; today's rate is used only for a
| currency the sale did not involve.
*/

beforeEach(function () {
    // Stored on the original sale (USD 12.00 paid USD 10 + R40 at 1 USD = 20 ZAR).
    $this->storedRates = ExchangeRates::of('USD', ['ZAR' => '20']);
    // The shop has since changed its rates.
    $this->today = ExchangeRates::of('USD', ['ZAR' => '18', 'ZWG' => '45']);
    $this->cash = CashDenominations::of(['USD' => '1.00', 'ZAR' => '1.00', 'ZWG' => '1.00']);
});

it('(f) refunds a mixed-currency sale at the stored rates, not today\'s', function () {
    $refund = new Payout(money('12.00', 'USD'), $this->storedRates->withFallback($this->today), $this->cash);

    $refund->give(PayoutKind::Cash, money('10.00', 'USD'));
    expectMoney($refund->suggest('ZAR'), '40.00', 'ZAR');   // stored 20, not today's 18 (which gives R36)

    $part = $refund->give(PayoutKind::Cash, money('40.00', 'ZAR'));
    expect((string) $part->rate)->toBe('20');

    $done = $refund->complete();

    expectMoney($done->rounding, '0.00', 'USD');
    expect(array_map(fn ($m) => (string) $m, $done->drawerEffects()))->toBe(['USD' => 'USD -10.00', 'ZAR' => 'ZAR -40.00']);
});

it('(f) uses today\'s rate for a currency the original sale did not involve, and records it', function () {
    $refund = new Payout(money('1.00', 'USD'), $this->storedRates->withFallback($this->today), $this->cash);

    $part = $refund->give(PayoutKind::Cash, money('45.00', 'ZWG'));

    expect((string) $part->rate)->toBe('45');
    expectMoney($part->inSaleCurrency, '1.00', 'USD');
});

it('(f) refunds part of a sale to store credit and part to EcoCash', function () {
    $refund = new Payout(money('3.00', 'USD'), $this->storedRates->withFallback($this->today), $this->cash);

    $refund->give(PayoutKind::Electronic, money('2.00', 'USD'), 'ecocash');
    $refund->give(PayoutKind::Wallet, money('1.00', 'USD'));

    $done = $refund->complete();

    expect($done->drawerEffects())->toBe([])
        ->and(array_map(fn ($m) => (string) $m, $done->walletCredits()))->toBe(['USD 1.00'])
        ->and($done->parts[0]->method)->toBe('ecocash');
});

it('requires a method for an electronic refund', function () {
    (new Payout(money('1.00', 'USD'), $this->storedRates, $this->cash))
        ->give(PayoutKind::Electronic, money('1.00', 'USD'));
})->throws(MoneyRuleViolation::class);

it('refuses a negative amount owed', function () {
    new Payout(money('-1.00', 'USD'), $this->storedRates, $this->cash);
})->throws(MoneyRuleViolation::class);

it('suggests nothing more once the refund is fully paid out', function () {
    $refund = new Payout(money('1.00', 'USD'), $this->today, $this->cash);
    $refund->give(PayoutKind::Cash, money('1.00', 'USD'));

    expectMoney($refund->suggest('ZAR'), '0.00', 'ZAR');
});

it('lets the shop keep a sub-coin remainder, ignoring cash in currencies without a rate', function () {
    $cash = CashDenominations::of(['GBP' => '0.01', 'USD' => '1.00']);
    $refund = new Payout(money('0.30', 'USD'), ExchangeRates::of('USD', ['ZAR' => '20']), $cash, RoundingDirection::Down);

    expectMoney($refund->complete()->rounding, '0.30', 'USD');
});

it('suggests in a Currency as well as an ISO code, and to the cent without cash in it', function () {
    // No ZWG cash: the suggestion is rounded to the minor unit, not a note.
    $refund = new Payout(money('1.01', 'USD'), $this->today, CashDenominations::of(['USD' => '1.00']));

    expectMoney($refund->suggest(Currency::of('ZWG')), '45.45', 'ZWG');
});

it('suggests nothing more once cash has paid more than was owed', function () {
    $refund = new Payout(money('0.50', 'USD'), $this->today, $this->cash);
    $refund->give(PayoutKind::Cash, money('1.00', 'USD'));

    expectMoney($refund->suggest('ZWG'), '0.00', 'ZWG');
});

it('pays cash in parts and takes them all from the drawer', function () {
    $refund = new Payout(money('12.00', 'USD'), $this->today, $this->cash);
    $refund->give(PayoutKind::Cash, money('5.00', 'USD'));
    $refund->give(PayoutKind::Cash, money('7.00', 'USD'));

    expect(array_map(fn ($m) => (string) $m, $refund->complete()->drawerEffects()))->toBe(['USD' => 'USD -12.00']);
});

it('refuses an electronic refund with an empty method', function () {
    (new Payout(money('1.00', 'USD'), $this->today, $this->cash))->give(PayoutKind::Electronic, money('1.00', 'USD'), '');
})->throws(MoneyRuleViolation::class);

it('never lets the shop keep a remainder when it handles no cash in any enabled currency', function () {
    $refund = new Payout(money('0.01', 'USD'), $this->today, CashDenominations::of([]), RoundingDirection::Nearest);

    $refund->complete();
})->throws(MoneyRuleViolation::class);
