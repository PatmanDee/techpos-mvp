<?php

use App\Domain\Money\PriceAdjustment;
use App\Domain\Money\PriceStep;
use Brick\Money\Money;

/*
| PRD-14, ADR 0021: a bulk price change. The sums are in
| /test-vectors/price-adjustments.json; these are the refusals.
*/

it('refuses a step in another currency', function () {
    PriceAdjustment::percent('5')->applyTo(Money::of('2.40', 'USD'), new PriceStep(Money::of('1', 'ZWG')));
})->throws(InvalidArgumentException::class, 'price step');

it('refuses an amount in another currency', function () {
    PriceAdjustment::amount(Money::of('1', 'ZWG'))->applyTo(Money::of('2.40', 'USD'), new PriceStep(Money::of('0.01', 'USD')));
})->throws(InvalidArgumentException::class, 'amount');

it('keeps the percentage and amount it was made with', function () {
    expect((string) PriceAdjustment::percent('-2.5')->percent)->toBe('-2.5')
        ->and(PriceAdjustment::percent('5')->amount)->toBeNull()
        ->and((string) PriceAdjustment::amount(Money::of('0.25', 'USD'))->amount)->toBe('USD 0.25')
        ->and(PriceAdjustment::amount(Money::of('0.25', 'USD'))->percent)->toBeNull();
});
