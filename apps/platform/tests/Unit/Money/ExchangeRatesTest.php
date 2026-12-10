<?php

use App\Domain\Money\ExchangeRates;

/*
| CUR-02, CUR-03, ADR 0002: shop rates per currency against the base,
| stored as "units per 1 base unit"; conversions round once, half up.
*/

beforeEach(function () {
    $this->rates = ExchangeRates::of('USD', ['ZWG' => '40', 'ZAR' => '20']);
});

it('treats the base currency as rate 1', function () {
    expect((string) $this->rates->rateFor('USD'))->toBe('1');
});

it('converts from the base into another currency', function () {
    expectMoney($this->rates->convert(money('0.50', 'USD'), 'ZWG'), '20.00', 'ZWG');
    expectMoney($this->rates->convert(money('0.50', 'USD'), 'ZAR'), '10.00', 'ZAR');
});

it('converts into the base currency', function () {
    expectMoney($this->rates->convert(money('40.00', 'ZAR'), 'USD'), '2.00', 'USD');
    expectMoney($this->rates->convert(money('130.00', 'ZWG'), 'USD'), '3.25', 'USD');
});

it('converts across two non-base currencies through the base, rounding once', function () {
    // R10 = USD 0.50 = ZWG 20
    expectMoney($this->rates->convert(money('10.00', 'ZAR'), 'ZWG'), '20.00', 'ZWG');
    // R0.01 = USD 0.0005 = ZWG 0.02 exactly; rounding twice would give ZWG 0.00 or 0.04
    expectMoney($this->rates->convert(money('0.01', 'ZAR'), 'ZWG'), '0.02', 'ZWG');
});

it('rounds conversions half up to the target minor unit', function () {
    $rates = ExchangeRates::of('USD', ['ZAR' => '18.37']);

    // R33.00 / 18.37 = 1.79640...
    expectMoney($rates->convert(money('33.00', 'ZAR'), 'USD'), '1.80', 'USD');
    // USD 0.50 * 18.37 = 9.185
    expectMoney($rates->convert(money('0.50', 'USD'), 'ZAR'), '9.19', 'ZAR');
});

it('returns the same amount when converting to its own currency', function () {
    expectMoney($this->rates->convert(money('12.34', 'ZWG'), 'ZWG'), '12.34', 'ZWG');
});

it('supports any configured currency, not just a fixed pair (CUR-01)', function () {
    $rates = ExchangeRates::of('USD', ['ZWG' => '40', 'ZAR' => '20', 'BWP' => '13.5']);

    expectMoney($rates->convert(money('27.00', 'BWP'), 'USD'), '2.00', 'USD');
});

it('refuses to convert a currency that is not enabled', function () {
    $this->rates->convert(money('1.00', 'BWP'), 'USD');
})->throws(InvalidArgumentException::class);

it('refuses zero, negative or over-precise rates', function (string $rate) {
    ExchangeRates::of('USD', ['ZWG' => $rate]);
})->with(['0', '-40', '40.0000001'])->throws(InvalidArgumentException::class);

it('refuses a rate for the base currency other than 1', function () {
    ExchangeRates::of('USD', ['USD' => '2']);
})->throws(InvalidArgumentException::class);

it('keeps stored rates and falls back to current rates for other currencies (refunds)', function () {
    $atSale = ExchangeRates::of('USD', ['ZWG' => '40']);
    $today = ExchangeRates::of('USD', ['ZWG' => '45', 'ZAR' => '18']);

    $rates = $atSale->withFallback($today);

    expect((string) $rates->rateFor('ZWG'))->toBe('40')
        ->and((string) $rates->rateFor('ZAR'))->toBe('18');
});

it('refuses to combine rate tables with different base currencies', function () {
    ExchangeRates::of('USD', [])->withFallback(ExchangeRates::of('ZWG', []));
})->throws(InvalidArgumentException::class);

it('accepts the base currency listed at rate 1 and keeps it out of the rate table', function () {
    $rates = ExchangeRates::of('USD', ['USD' => '1', 'ZAR' => '20']);

    expect(array_map('strval', $rates->all()))->toBe(['ZAR' => '20'])
        ->and((string) $rates->rateFor('USD'))->toBe('1');
});
