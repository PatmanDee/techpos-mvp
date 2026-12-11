<?php

use App\Domain\Money\ExchangeRates;
use App\Domain\Money\Pricing;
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
    it('averages existing and received stock', function () {
        // 10 @ 1.00 + 30 @ 1.40 = 52.00 / 40 = 1.30
        expectMoney(WeightedAverageCost::afterReceipt('10', money('1.00', 'USD'), '30', money('1.40', 'USD')), '1.30', 'USD');
    });

    it('rounds the new unit cost half up', function () {
        // 1 @ 1.00 + 2 @ 1.01 = 3.02 / 3 = 1.00667
        expectMoney(WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '2', money('1.01', 'USD')), '1.01', 'USD');
    });

    it('handles weighed stock with decimal quantities', function () {
        // 2.5 @ 4.00 + 0.5 @ 5.00 = 12.50 / 3 = 4.1667
        expectMoney(WeightedAverageCost::afterReceipt('2.5', money('4.00', 'USD'), '0.5', money('5.00', 'USD')), '4.17', 'USD');
    });

    it('uses the received cost when nothing (or less than nothing) is on hand', function (string $onHand) {
        expectMoney(WeightedAverageCost::afterReceipt($onHand, money('9.99', 'USD'), '12', money('2.50', 'USD')), '2.50', 'USD');
    })->with(['0', '-3']);

    it('refuses a non-positive received quantity or mixed currencies', function (Closure $call) {
        $call();
    })->with([
        fn () => WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '0', money('1.00', 'USD')),
        fn () => WeightedAverageCost::afterReceipt('1', money('1.00', 'USD'), '1', money('1.00', 'ZWG')),
    ])->throws(InvalidArgumentException::class);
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
