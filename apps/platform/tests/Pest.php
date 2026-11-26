<?php

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test case binding
|--------------------------------------------------------------------------
|
| Feature tests boot Laravel and run against PostgreSQL (techpos_test),
| rebuilt by RefreshDatabase. Unit tests are plain PHP: the money kernel
| must be testable without the framework or a database.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Money from a decimal string, e.g. money('9.50', 'USD'). Strings only:
 * money never passes through a float, even in tests.
 */
function money(string $amount, string $currency): Money
{
    return Money::of($amount, $currency);
}

/**
 * Asserts a Money equals the given decimal amount and currency.
 */
function expectMoney(Money $actual, string $amount, string $currency): void
{
    expect($actual->getCurrency()->getCurrencyCode())->toBe($currency)
        ->and((string) $actual->getAmount())->toBe((string) money($amount, $currency)->getAmount());
}
