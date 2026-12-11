<?php

use App\Domain\Money\Payments\FeeRule;
use App\Domain\Money\Payments\MethodPrice;
use App\Domain\Money\Payments\MethodPriceRule;
use App\Domain\Money\Payments\PaymentFee;
use Brick\Money\Money;

/*
| CUR-09: price per payment method, applied only to the amount paid by that
| method. PAY-12: fee per electronic tender (percentage plus fixed amount).
*/

it('adds a percentage surcharge to the amount paid by that method (spec A.2)', function () {
    expectMoney(MethodPrice::adjustmentFor(money('2.00', 'USD'), MethodPriceRule::surcharge('3')), '0.06', 'USD');
});

it('combines a percentage and a fixed surcharge', function () {
    $rule = MethodPriceRule::surcharge('2', money('0.10', 'USD'));

    expectMoney(MethodPrice::adjustmentFor(money('10.00', 'USD'), $rule), '0.30', 'USD');
});

it('gives a method discount as a negative adjustment, never more than the amount', function () {
    expectMoney(MethodPrice::adjustmentFor(money('10.00', 'USD'), MethodPriceRule::discount('5')), '-0.50', 'USD');
    expectMoney(MethodPrice::adjustmentFor(money('1.00', 'USD'), MethodPriceRule::discount('0', money('5.00', 'USD'))), '-1.00', 'USD');
});

it('rounds the surcharge half up', function () {
    // 3% of 1.50 = 0.045 -> 0.05
    expectMoney(MethodPrice::adjustmentFor(money('1.50', 'USD'), MethodPriceRule::surcharge('3')), '0.05', 'USD');
});

it('calculates a 2% fee on a USD 50 tender (spec A.2)', function () {
    expectMoney(PaymentFee::for(money('50.00', 'USD'), FeeRule::of('2')), '1.00', 'USD');
});

it('calculates a fee of percentage plus fixed amount, half up', function () {
    // IMTT-style 1.5% on ZWG 333.33 = 4.99995 -> 5.00, plus fixed 0.50
    expectMoney(PaymentFee::for(money('333.33', 'ZWG'), FeeRule::of('1.5', money('0.50', 'ZWG'))), '5.50', 'ZWG');
});

it('refuses a fixed amount in another currency or a negative percentage', function (Closure $call) {
    $call();
})->with([
    fn () => MethodPrice::adjustmentFor(money('1.00', 'USD'), MethodPriceRule::surcharge('0', money('1.00', 'ZWG'))),
    fn () => PaymentFee::for(money('1.00', 'USD'), FeeRule::of('0', money('1.00', 'ZAR'))),
    fn () => MethodPriceRule::surcharge('-1'),
    fn () => FeeRule::of('-1'),
])->throws(InvalidArgumentException::class);

// ADR 0025: a method discount as one negative line per VAT category.
it('refuses a positive method discount or lines in another currency', function (Closure $call) {
    $call();
})->with([
    'positive' => fn () => MethodPrice::discountLines(Money::ofMinor(5, 'USD'), [['standard', Money::ofMinor(100, 'USD')]]),
    'currency' => fn () => MethodPrice::discountLines(Money::ofMinor(-5, 'USD'), [['standard', Money::ofMinor(100, 'ZWG')]]),
])->throws(InvalidArgumentException::class);

it('pays nothing towards a balance that is already settled', function () {
    $portion = MethodPrice::portionPaidBy(Money::of('5.00', 'USD'), Money::zero('USD'), MethodPriceRule::surcharge('2'));

    expect((string) $portion->portion)->toBe('USD 0.00')
        ->and((string) $portion->adjustment)->toBe('USD 0.00');
});

it('gives no discount lines for a sale without item lines', function () {
    expect(MethodPrice::discountLines(Money::of('-1.00', 'USD'), []))->toBe([]);
});

it('keeps a VAT category code that looks like a number as text (CUR-09)', function () {
    $lines = MethodPrice::discountLines(Money::of('-1.00', 'USD'), [['15', Money::of('10.00', 'USD')]]);

    expect($lines[0][0])->toBe('15')
        ->and((string) $lines[0][1])->toBe('USD -1.00');
});
