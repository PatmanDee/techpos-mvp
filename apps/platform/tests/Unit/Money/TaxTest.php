<?php

use App\Domain\Money\Tax;

/*
| TAX-04, TAX-06: tax included in or added to an amount, half up.
*/

it('extracts tax included in a gross amount', function (string $gross, string $rate, string $tax) {
    expectMoney(Tax::includedIn(money($gross, 'USD'), $rate), $tax, 'USD');
})->with([
    'standard 15.5%' => ['115.50', '15.5', '15.50'],
    'standard on 10.00' => ['10.00', '15.5', '1.34'],     // 10 * 15.5 / 115.5 = 1.3419...
    'zero-rated' => ['10.00', '0', '0.00'],
]);

it('calculates tax added to a net amount', function (string $net, string $rate, string $tax) {
    expectMoney(Tax::addedTo(money($net, 'USD'), $rate), $tax, 'USD');
})->with([
    ['100.00', '15.5', '15.50'],
    ['10.00', '15.5', '1.55'],
    ['0.03', '15.5', '0.00'],   // 0.00465
    ['0.04', '15.5', '0.01'],   // 0.0062
    ['10.00', '0', '0.00'],
]);

it('refuses a negative tax rate', function () {
    Tax::includedIn(money('1.00', 'USD'), '-1');
})->throws(InvalidArgumentException::class);
