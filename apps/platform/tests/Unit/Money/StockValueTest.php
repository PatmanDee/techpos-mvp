<?php

use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\StockValue;
use Brick\Money\Money;

/*
| INV-07, ADR 0027: stock is valued in the currency its costs are kept in
| (the base currency). The sums are in /test-vectors/stock-values.json;
| these are the refusals.
*/

it('refuses a line in another currency', function () {
    StockValue::total([['1', Money::ofMinor(100, 'USD')], ['1', Money::ofMinor(100, 'ZWG')]], 'USD');
})->throws(MoneyRuleViolation::class);

it('refuses a line in another currency when valuing stock on hand', function () {
    StockValue::onHand([['1', Money::ofMinor(100, 'ZWG')]], 'USD');
})->throws(MoneyRuleViolation::class);

it('refuses a quantity that is not a number', function () {
    StockValue::of('two', Money::ofMinor(100, 'USD'));
})->throws(MoneyRuleViolation::class);

it('refuses a line in another currency when totalling a count\'s differences', function () {
    StockValue::variances([['1', Money::ofMinor(100, 'USD')], ['-1', Money::ofMinor(100, 'ZWG')]], 'USD');
})->throws(MoneyRuleViolation::class);
