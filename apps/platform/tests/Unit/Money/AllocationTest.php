<?php

use App\Domain\Money\Allocation;
use Brick\Money\Money;

/*
| ADR 0002: cart discounts and category tax are split across lines with the
| largest-remainder method, so the parts always add up exactly.
*/

function minorAmounts(array $parts): array
{
    return array_map(fn (Money $m) => $m->getMinorAmount()->toInt(), $parts);
}

it('splits in proportion to the weights', function () {
    expect(minorAmounts(Allocation::largestRemainder(money('10.00', 'USD'), [1, 1])))->toBe([500, 500])
        ->and(minorAmounts(Allocation::largestRemainder(money('10.00', 'USD'), [300, 100])))->toBe([750, 250]);
});

it('gives leftover cents to the largest fractional remainders', function () {
    // 100 cents over weights 1,1,1 -> 33.33 each -> 34, 33, 33 (ties go to the earliest line)
    expect(minorAmounts(Allocation::largestRemainder(money('1.00', 'USD'), [1, 1, 1])))->toBe([34, 33, 33]);
    // 10 cents over 30,30,40 -> 3, 3, 4 exactly
    expect(minorAmounts(Allocation::largestRemainder(money('0.10', 'USD'), [30, 30, 40])))->toBe([3, 3, 4]);
    // 10 cents over 1,2 -> 3.33, 6.67 -> 3, 7 (largest remainder wins, not the first line)
    expect(minorAmounts(Allocation::largestRemainder(money('0.10', 'USD'), [1, 2])))->toBe([3, 7]);
});

it('always adds up to the total', function () {
    $parts = Allocation::largestRemainder(money('123.45', 'ZWG'), [7, 13, 1, 0, 29]);

    expect(array_sum(minorAmounts($parts)))->toBe(12345)
        ->and(minorAmounts($parts)[3])->toBe(0);
});

it('splits equally when every weight is zero', function () {
    expect(minorAmounts(Allocation::largestRemainder(money('0.05', 'USD'), [0, 0])))->toBe([3, 2]);
});

it('allocates negative totals symmetrically', function () {
    expect(minorAmounts(Allocation::largestRemainder(money('-1.00', 'USD'), [1, 1, 1])))->toBe([-34, -33, -33]);
});

it('refuses mixed weights that add up to zero, or an empty list', function (array $weights) {
    Allocation::largestRemainder(money('1.00', 'USD'), $weights);
})->with([[[1, -1]], [[2, -1, -1]], [[]]])->throws(InvalidArgumentException::class);

// ADR 0025: a method discount line is a negative weight in its tax group.
it('gives a negative weight a negative share, and the parts still add up', function () {
    $parts = Allocation::largestRemainder(money('1.17', 'USD'), [1000, -100]);

    expect(minorAmounts($parts))->toBe([130, -13]);
});

it('allocates across weights that are all negative as across their sizes', function () {
    expect(minorAmounts(Allocation::largestRemainder(money('0.07', 'USD'), [-1, -2])))->toBe([2, 5]);
});
