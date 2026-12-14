<?php

use App\Domain\Money\Exchange;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Payments\FeeRule;
use App\Domain\Money\Settlement\CashDenominations;
use App\Domain\Money\Settlement\Payout;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\Settlement;
use App\Domain\Money\Settlement\TenderKind;

/*
| RET-04, ADR 0026 part 9: the exchange rules beyond the shared vectors
| (test-vectors/exchanges.json and the exchange cases in settlement.json
| and refund-payouts.json).
*/

function exchangeRates(): ExchangeRates
{
    return ExchangeRates::of('USD', ['ZWG' => '40']);
}

function exchangeCash(): CashDenominations
{
    return CashDenominations::ofMinor(['USD' => 100, 'ZWG' => 100]);
}

it('refuses a negative amount on either side of an exchange', function () {
    expect(fn () => Exchange::split(money('-1.00', 'USD'), money('5.00', 'USD')))->toThrow(MoneyRuleViolation::class)
        ->and(fn () => Exchange::split(money('1.00', 'USD'), money('-5.00', 'USD')))->toThrow(MoneyRuleViolation::class);
});

it('takes an exchange credit only in the sale currency', function () {
    $sale = new Settlement(money('20.00', 'USD'), exchangeRates(), exchangeCash());

    expect(fn () => $sale->pay(TenderKind::Exchange, 'exchange', money('400.00', 'ZWG')))
        ->toThrow(MoneyRuleViolation::class, 'An exchange credit must be in the sale currency.');
});

it('never lets an exchange credit pay more than the balance', function () {
    $sale = new Settlement(money('20.00', 'USD'), exchangeRates(), exchangeCash());

    expect(fn () => $sale->pay(TenderKind::Exchange, 'exchange', money('20.01', 'USD')))->toThrow(MoneyRuleViolation::class);
    expect($sale->pay(TenderKind::Exchange, 'exchange', money('20.00', 'USD'))->rate->isEqualTo(1))->toBeTrue();
});

it('charges no fee on an exchange credit', function () {
    $sale = new Settlement(money('20.00', 'USD'), exchangeRates(), exchangeCash());

    expect(fn () => $sale->pay(TenderKind::Exchange, 'exchange', money('5.00', 'USD'), fee: FeeRule::of('1', null)))
        ->toThrow(MoneyRuleViolation::class, 'An exchange credit carries no fee.');
});

it('never gives change to the account (CRD-01, ADR 0033)', function () {
    $sale = new Settlement(money('9.50', 'USD'), exchangeRates(), exchangeCash());
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expect(fn () => $sale->giveChange(PayoutKind::Account, money('0.50', 'USD')))
        ->toThrow(MoneyRuleViolation::class, 'Change is given in cash or to the wallet only.');
});

it('never gives change as an exchange credit', function () {
    $sale = new Settlement(money('9.50', 'USD'), exchangeRates(), exchangeCash());
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expect(fn () => $sale->giveChange(PayoutKind::Exchange, money('0.50', 'USD')))
        ->toThrow(MoneyRuleViolation::class, 'Change is given in cash or to the wallet only.');
});

it('puts a refund on a new sale only in the refund currency and never more than is owed', function () {
    $payout = new Payout(money('20.00', 'USD'), exchangeRates(), exchangeCash());

    expect(fn () => $payout->give(PayoutKind::Exchange, money('400.00', 'ZWG')))
        ->toThrow(MoneyRuleViolation::class, 'An exchange credit must be in the sale currency.')
        ->and(fn () => $payout->give(PayoutKind::Exchange, money('20.01', 'USD')))
        ->toThrow(MoneyRuleViolation::class);

    $part = $payout->give(PayoutKind::Exchange, money('12.34', 'USD'));

    expect((string) $part->inSaleCurrency)->toBe('USD 12.34')
        ->and((string) $payout->outstanding())->toBe('USD 7.66');
});
