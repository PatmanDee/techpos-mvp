<?php

use App\Domain\Money\Rounding;
use App\Domain\Money\RoundingDirection;
use Brick\Math\BigRational;

/*
| CUR-05, ADR 0002: one rounding function per rule, half-up by default.
*/

it('rounds an exact amount to the currency minor unit, half up', function (string $exact, string $expected) {
    expectMoney(Rounding::toMinor(BigRational::of($exact), 'USD'), $expected, 'USD');
})->with([
    ['1.005', '1.01'],
    ['1.004', '1.00'],
    ['1.0049999', '1.00'],
    ['2/3', '0.67'],
    ['0', '0.00'],
    ['-1.005', '-1.01'],
]);

it('rounds to an increment in the requested direction', function (string $amount, string $increment, RoundingDirection $direction, string $expected) {
    expectMoney(
        Rounding::toIncrement(BigRational::of($amount), money($increment, 'ZWG'), $direction),
        $expected,
        'ZWG',
    );
})->with([
    'up to 5.00' => ['12.00', '5.00', RoundingDirection::Up, '15.00'],
    'down to 5.00' => ['12.00', '5.00', RoundingDirection::Down, '10.00'],
    'nearest to 5.00 (below half)' => ['12.00', '5.00', RoundingDirection::Nearest, '10.00'],
    'nearest to 5.00 (half)' => ['12.50', '5.00', RoundingDirection::Nearest, '15.00'],
    'already a multiple' => ['20.00', '5.00', RoundingDirection::Up, '20.00'],
    'up from a sub-cent exact amount' => ['9.185', '0.10', RoundingDirection::Up, '9.20'],
    'up by one cent increment' => ['9.185', '0.01', RoundingDirection::Up, '9.19'],
    'nearest 0.05 price rounding' => ['2.53', '0.05', RoundingDirection::Nearest, '2.55'],
    'nearest 0.05 price rounding down' => ['2.52', '0.05', RoundingDirection::Nearest, '2.50'],
    'zero stays zero' => ['0', '5.00', RoundingDirection::Up, '0.00'],
]);

it('refuses a zero or negative increment', function (string $increment) {
    Rounding::toIncrement(BigRational::of('1'), money($increment, 'USD'), RoundingDirection::Up);
})->with(['0.00', '-0.05'])->throws(InvalidArgumentException::class);
