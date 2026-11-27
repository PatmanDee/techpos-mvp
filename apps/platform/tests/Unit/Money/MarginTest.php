<?php

use App\Domain\Money\Margin;
use App\Domain\Money\MoneyRuleViolation;
use Brick\Money\Money;

/*
| ADR 0017: margins compare a price and a cost in the same currency. The
| sums are in /test-vectors/margin.json; these are the refusals.
*/

it('refuses a cost in another currency', function () {
    Margin::of(Money::ofMinor(1000, 'USD'), Money::ofMinor(500, 'ZWG'), '15.5', true);
})->throws(MoneyRuleViolation::class);

it('says whether a price is below cost', function () {
    expect(Margin::of(Money::ofMinor(100, 'USD'), Money::ofMinor(95, 'USD'), '15.5', true)->isBelowCost())->toBeTrue()
        ->and(Margin::of(Money::ofMinor(231, 'USD'), Money::ofMinor(150, 'USD'), '15.5', true)->isBelowCost())->toBeFalse();
});
