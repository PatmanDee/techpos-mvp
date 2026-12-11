<?php

use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\SubscriptionCharge;
use Brick\Money\Money;

/*
| ADR 0016: a plan is priced per shop per month, an add-on per device or per
| business. The vectors in /test-vectors/subscription.json hold the sums;
| these are the refusals.
*/

it('refuses a negative number of shops or devices', function (int $shops, int $quantity) {
    SubscriptionCharge::monthly(Money::ofMinor(1000, 'USD'), $shops, [[Money::ofMinor(1000, 'USD'), $quantity]]);
})->with([
    'shops' => [-1, 1],
    'devices' => [1, -1],
])->throws(MoneyRuleViolation::class);

it('refuses an add-on priced in another currency', function () {
    SubscriptionCharge::monthly(Money::ofMinor(1000, 'USD'), 1, [[Money::ofMinor(1000, 'ZWG'), 1]]);
})->throws(MoneyRuleViolation::class);

it('charges nothing per shop for a business with no shops yet', function () {
    expect((string) SubscriptionCharge::monthly(Money::ofMinor(1000, 'USD'), 0))->toBe('USD 0.00');
});
