<?php

use App\Domain\Money\Cart\CartCalculator;
use App\Domain\Money\Cart\CartLine;
use App\Domain\Money\Cart\CartTotals;
use App\Domain\Money\Cart\Discount;
use App\Domain\Money\Cart\TaxCategory;
use Brick\Money\Currency;
use Brick\Money\Money;

/*
| POS-04, POS-05, PRD-04, TAX-01 to TAX-04, ADR 0002: line amounts, line and
| cart discounts, VAT per tax category on the receipt total, allocated to
| lines so every line and the receipt add up exactly.
*/

function standard(): TaxCategory
{
    return TaxCategory::of('standard', '15.5');
}

function line(string $id, string $price, string $qty = '1', ?TaxCategory $tax = null, ?Discount $discount = null, string $currency = 'USD'): CartLine
{
    return CartLine::of($id, money($price, $currency), $qty, $tax ?? standard(), $discount);
}

function expectAddsUp(CartTotals $totals): void
{
    $currency = $totals->total->getCurrency();
    $sum = fn (callable $pick) => array_reduce($totals->lines, fn (Money $carry, $l) => $carry->plus($pick($l)), Money::zero($currency));

    expect((string) $sum(fn ($l) => $l->total))->toBe((string) $totals->total)
        ->and((string) $sum(fn ($l) => $l->tax))->toBe((string) $totals->taxTotal)
        ->and((string) $sum(fn ($l) => $l->gross))->toBe((string) $totals->subtotal)
        ->and((string) $sum(fn ($l) => $l->lineDiscount->plus($l->cartDiscount)))->toBe((string) $totals->discountTotal);
}

it('extracts VAT per category from tax-inclusive prices and allocates it to lines', function () {
    $totals = CartCalculator::calculate('USD', [
        line('a', '2.00', '3'),
        line('b', '4.00'),
    ], pricesIncludeTax: true);

    // 10.00 * 15.5 / 115.5 = 1.3419 -> 1.34, split 600:400 -> 80.4 : 53.6 -> 80 + 54
    expectMoney($totals->total, '10.00', 'USD');
    expectMoney($totals->taxTotal, '1.34', 'USD');
    expectMoney($totals->lines[0]->tax, '0.80', 'USD');
    expectMoney($totals->lines[1]->tax, '0.54', 'USD');
    expectMoney($totals->taxByCategory['standard'], '1.34', 'USD');
    expectAddsUp($totals);
});

it('adds VAT on top of tax-exclusive prices', function () {
    $totals = CartCalculator::calculate('USD', [
        line('a', '2.00', '3'),
        line('b', '4.00'),
    ], pricesIncludeTax: false);

    expectMoney($totals->taxTotal, '1.55', 'USD');
    expectMoney($totals->total, '11.55', 'USD');
    expectMoney($totals->lines[0]->total, '6.93', 'USD');
    expectMoney($totals->lines[1]->total, '4.62', 'USD');
    expectAddsUp($totals);
});

it('computes tax on the category total, not by summing rounded line taxes', function () {
    // Three lines of 0.10: per-line tax would be 0.01 each (0.03 total);
    // on the total, 0.30 * 15.5 / 115.5 = 0.0403 -> 0.04.
    $totals = CartCalculator::calculate('USD', [
        line('a', '0.10'), line('b', '0.10'), line('c', '0.10'),
    ], pricesIncludeTax: true);

    expectMoney($totals->taxTotal, '0.04', 'USD');
    expectAddsUp($totals);
});

it('handles decimal quantities for weighed items, rounding the line half up (PRD-04)', function () {
    $totals = CartCalculator::calculate('USD', [line('sugar', '3.99', '1.255')], pricesIncludeTax: true);

    // 3.99 * 1.255 = 5.00745 -> 5.01
    expectMoney($totals->total, '5.01', 'USD');
});

it('applies a line discount, then spreads a cart discount across lines', function () {
    $totals = CartCalculator::calculate('USD', [
        line('a', '2.00', '3', discount: Discount::percent('10')),
        line('b', '4.00'),
    ], pricesIncludeTax: true, cartDiscount: Discount::fixed(money('1.00', 'USD')));

    // a: 6.00 - 0.60 = 5.40; b: 4.00. Cart discount 1.00 split 540:400 -> 57.4 : 42.6 -> 57 + 43
    expectMoney($totals->lines[0]->lineDiscount, '0.60', 'USD');
    expectMoney($totals->lines[0]->cartDiscount, '0.57', 'USD');
    expectMoney($totals->lines[1]->cartDiscount, '0.43', 'USD');
    expectMoney($totals->discountTotal, '1.60', 'USD');
    expectMoney($totals->total, '8.40', 'USD');
    expectAddsUp($totals);
});

it('caps a fixed discount at the amount it applies to', function () {
    $totals = CartCalculator::calculate('USD', [
        line('a', '2.00', discount: Discount::fixed(money('5.00', 'USD'))),
    ], pricesIncludeTax: true);

    expectMoney($totals->lines[0]->lineDiscount, '2.00', 'USD');
    expectMoney($totals->total, '0.00', 'USD');
});

it('keeps standard, zero-rated and exempt categories separate', function () {
    $totals = CartCalculator::calculate('USD', [
        line('bread', '1.00', tax: TaxCategory::of('zero', '0')),
        line('soap', '2.31'),
        line('school-fees', '5.00', tax: TaxCategory::of('exempt', '0')),
    ], pricesIncludeTax: true);

    // only soap carries VAT: 2.31 * 15.5 / 115.5 = 0.31
    expectMoney($totals->taxByCategory['standard'], '0.31', 'USD');
    expectMoney($totals->taxByCategory['zero'], '0.00', 'USD');
    expectMoney($totals->taxByCategory['exempt'], '0.00', 'USD');
    expectMoney($totals->total, '8.31', 'USD');
    expectAddsUp($totals);
});

it('charges no tax when the business is not VAT-registered (TAX-01)', function () {
    $totals = CartCalculator::calculate('USD', [line('a', '10.00')], pricesIncludeTax: false, taxEnabled: false);

    expectMoney($totals->taxTotal, '0.00', 'USD');
    expectMoney($totals->total, '10.00', 'USD');
    expect($totals->taxByCategory)->toBe([]);
});

it('treats a line that overrides tax-inclusion separately, e.g. a method surcharge', function () {
    $totals = CartCalculator::calculate('USD', [
        line('a', '10.00'),
        CartLine::of('surcharge', money('0.30', 'USD'), '1', standard(), priceIncludesTax: true),
    ], pricesIncludeTax: false);

    // a: 10.00 + 1.55 VAT; surcharge 0.30 already includes 0.04 VAT
    expectMoney($totals->lines[0]->total, '11.55', 'USD');
    expectMoney($totals->lines[1]->total, '0.30', 'USD');
    expectMoney($totals->lines[1]->tax, '0.04', 'USD');
    expectMoney($totals->total, '11.85', 'USD');
    expectAddsUp($totals);
});

it('prices a sale in ZWG just as in USD', function () {
    $totals = CartCalculator::calculate('ZWG', [line('a', '400.00', currency: 'ZWG')], pricesIncludeTax: true);

    expectMoney($totals->total, '400.00', 'ZWG');
    expectMoney($totals->taxTotal, '53.68', 'ZWG');   // 400 * 15.5 / 115.5 = 53.679
});

it('refuses invalid lines', function (Closure $make) {
    CartCalculator::calculate('USD', [$make()], pricesIncludeTax: true);
})->with([
    'price in another currency' => fn () => line('a', '1.00', currency: 'ZWG'),
    'zero quantity' => fn () => line('a', '1.00', '0'),
    'negative quantity' => fn () => line('a', '1.00', '-1'),
    'quantity beyond 3 decimals' => fn () => line('a', '1.00', '1.2345'),
    'negative price' => fn () => line('a', '-1.00'),
    'discount on an adjustment line' => fn () => CartLine::of('s', money('0.50', 'USD'), '1', standard(), Discount::percent('10'), true, adjustment: true),
    'discount over 100%' => fn () => line('a', '1.00', discount: Discount::percent('101')),
])->throws(InvalidArgumentException::class);

// ADR 0025: method surcharges and discounts are adjustment lines.
it('gives an adjustment line no share of the cart discount, and lets it be negative', function () {
    $totals = CartCalculator::calculate('USD', [
        line('a', '10.00'),
        CartLine::of('s', money('0.50', 'USD'), '1', standard(), priceIncludesTax: true, adjustment: true),
        CartLine::of('d', money('-0.20', 'USD'), '1', standard(), priceIncludesTax: true, adjustment: true),
    ], pricesIncludeTax: true, cartDiscount: Discount::fixed(money('1.00', 'USD')));

    expect((string) $totals->lines[0]->cartDiscount)->toBe('USD 1.00')
        ->and($totals->lines[1]->cartDiscount->isZero())->toBeTrue()
        ->and($totals->lines[2]->cartDiscount->isZero())->toBeTrue()
        ->and((string) $totals->lines[2]->total)->toBe('USD -0.20')
        ->and((string) $totals->total)->toBe('USD 9.30');
    expectAddsUp($totals);
});

it('compares a discount with a role limit in one currency only', function () {
    Discount::withinLimit(money('0.01', 'USD'), money('1.00', 'ZWG'), '5');
})->throws(InvalidArgumentException::class);

it('takes the sale currency as a Currency as well as an ISO code', function () {
    $totals = CartCalculator::calculate(Currency::of('USD'), [line('a', '2.00')], true);

    expect((string) $totals->total)->toBe('USD 2.00');
});

it('tells a role limit apart from a discount one cent above it (POS-05)', function () {
    expect(Discount::withinLimit(money('10.00', 'USD'), money('100.00', 'USD'), '10'))->toBeTrue()
        ->and(Discount::withinLimit(money('10.01', 'USD'), money('100.00', 'USD'), '10'))->toBeFalse();
});

it('refuses a tax category without a code or with a negative rate', function (string $code, string $rate) {
    TaxCategory::of($code, $rate);
})->with([
    'no code' => ['', '15'],
    'negative rate' => ['standard', '-1'],
])->throws(InvalidArgumentException::class);
