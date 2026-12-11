<?php

use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Pricing;
use App\Domain\Money\PurchaseCost;
use App\Domain\Money\QuickCash;
use App\Domain\Money\ReceiptNumber;
use App\Domain\Money\RoundingDirection;
use App\Domain\Money\WeightedAverageCost;
use Brick\Money\Currency;

/*
| INV-07, SUP-04: weighted average cost. CUR-04(b), CUR-05: derived prices.
| RCP-06, section 7.3: receipt numbers unique per device without connectivity.
*/

describe('weighted average cost', function () {
    // The sums are in /test-vectors/weighted-average-cost.json; these are the refusals.
    it('refuses what cannot be received or reversed', function (Closure $call) {
        $call();
    })->with([
        'nothing received' => fn () => WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '0', money('1.00', 'USD')),
        'less than nothing received' => fn () => WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '-1', money('1.00', 'USD')),
        'a value below zero' => fn () => WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '1', money('-0.01', 'USD')),
        'mixed currencies' => fn () => WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '1', money('1.00', 'ZWG')),
        'mixed currencies with nothing on hand' => fn () => WeightedAverageCost::afterReceipt('0', money('1.00', 'USD'), '1', money('1.00', 'ZWG')),
        'a quantity that is not a number' => fn () => WeightedAverageCost::afterReceipt('one', null, '1', money('1.00', 'USD')),
        'nothing reversed' => fn () => WeightedAverageCost::afterReversal('5', money('1.00', 'USD'), '0', money('1.00', 'USD')),
        'a reversed value below zero' => fn () => WeightedAverageCost::afterReversal('5', money('1.00', 'USD'), '1', money('-0.01', 'USD')),
        'a reversal in another currency' => fn () => WeightedAverageCost::afterReversal('5', money('1.00', 'USD'), '1', money('1.00', 'ZWG')),
    ])->throws(MoneyRuleViolation::class);
});

describe('purchase costs', function () {
    it('adds up a receipt\'s line totals, below zero for a reversal', function () {
        expectMoney(PurchaseCost::total([money('51.00', 'USD'), money('2.40', 'USD')], 'USD'), '53.40', 'USD');
        expectMoney(PurchaseCost::total([money('-51.00', 'USD')], 'USD'), '-51.00', 'USD');
        expectMoney(PurchaseCost::total([], 'ZWG'), '0.00', 'ZWG');
    });

    // The sums are in /test-vectors/purchase-costs.json; these are the refusals.
    it('refuses what a received line cannot be', function (Closure $call) {
        $call();
    })->with([
        'nothing received' => fn () => PurchaseCost::lineTotal('0', money('1.00', 'USD')),
        'a cost below zero' => fn () => PurchaseCost::lineTotal('1', money('-1.00', 'USD')),
        'a quantity that is not a number' => fn () => PurchaseCost::lineTotal('two', money('1.00', 'USD')),
        'a currency without a rate' => fn () => PurchaseCost::inBase(money('1.00', 'ZAR'), ExchangeRates::of('USD', ['ZWG' => '26.75'])),
        'no units' => fn () => PurchaseCost::perUnit(money('1.00', 'USD'), '0'),
        'a line in another currency' => fn () => PurchaseCost::total([money('1.00', 'USD'), money('1.00', 'ZWG')], 'USD'),
    ])->throws(MoneyRuleViolation::class);
});

describe('derived prices', function () {
    it('derives a ZWG price from the USD base price and rounds it to the shop step', function () {
        $rates = ExchangeRates::of('USD', ['ZWG' => '26.75']);

        // 1.99 * 26.75 = 53.2325 -> nearest 0.50 = 53.00
        expectMoney(Pricing::derive(money('1.99', 'USD'), $rates, 'ZWG', money('0.50', 'ZWG')), '53.00', 'ZWG');
        // without a step: nearest cent
        expectMoney(Pricing::derive(money('1.99', 'USD'), $rates, 'ZWG'), '53.23', 'ZWG');
    });

    it('can round derived prices up instead of to the nearest step', function () {
        $rates = ExchangeRates::of('USD', ['ZWG' => '26.75']);

        expectMoney(Pricing::derive(money('1.99', 'USD'), $rates, 'ZWG', money('0.50', 'ZWG'), RoundingDirection::Up), '53.50', 'ZWG');
    });

    it('takes the currency as a Currency as well as an ISO code', function () {
        $rates = ExchangeRates::of('USD', ['ZWG' => '26.75']);

        expectMoney(Pricing::derive(money('1.99', 'USD'), $rates, Currency::of('ZWG')), '53.23', 'ZWG');
    });
});

describe('receipt numbers', function () {
    it('formats the device prefix and a zero-padded sequence', function () {
        expect(ReceiptNumber::format('HRE1-POS2', 153))->toBe('HRE1-POS2-000153')
            ->and(ReceiptNumber::format('HRE1-POS2', 1234567))->toBe('HRE1-POS2-1234567');
    });

    it('parses a receipt number back into prefix and sequence', function () {
        expect(ReceiptNumber::parse('HRE1-POS2-000153'))->toBe(['prefix' => 'HRE1-POS2', 'sequence' => 153]);
    });

    it('starts the sequence at 1', function () {
        expect(ReceiptNumber::format('POS1', 1))->toBe('POS1-000001')
            ->and(ReceiptNumber::parse('POS1-000001'))->toBe(['prefix' => 'POS1', 'sequence' => 1]);
    });

    it('refuses bad prefixes and sequences', function (string $prefix, int $sequence) {
        ReceiptNumber::format($prefix, $sequence);
    })->with([
        ['hre1-pos2', 1],
        ['HRE1 POS2', 1],
        ['', 1],
        ['HRE1-POS2', 0],
        ['HRE1-POS2', -5],
    ])->throws(InvalidArgumentException::class);

    it('refuses to parse a malformed receipt number', function (string $receipt) {
        ReceiptNumber::parse($receipt);
    })->with(['HRE1-POS2', 'HRE1-POS2-12', 'HRE1-POS2-000000', "HRE1-POS2-000153\n"])
        ->throws(InvalidArgumentException::class);
});

describe('quick cash', function () {
    it('lists each currency\'s notes smallest first, as the suggestions rely on (POS-08)', function () {
        foreach (QuickCash::BANKNOTES as $notes) {
            $sorted = $notes;
            sort($sorted);

            expect($notes)->toBe($sorted);
        }
    });
});
