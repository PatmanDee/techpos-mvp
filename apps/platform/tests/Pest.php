<?php

use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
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
 * Creates a business through the real onboarding action, with an owner,
 * the system roles, one store and one counter. Leaves no business context set.
 */
function createBusiness(string $name = 'Test Shop', string $storeCode = 'HRE1', ?User $owner = null): Business
{
    $business = app(CreateBusiness::class)->handle(
        $owner ?? User::factory()->create(),
        new NewBusiness(
            name: $name,
            businessType: BusinessType::General,
            storeName: 'Main shop',
            storeCode: $storeCode,
        ),
    );

    app(TenantContext::class)->forget();

    return $business;
}

/**
 * Sets the business context. With a callback, runs it in that business and
 * restores the previous context afterwards, returning the callback's result.
 */
function inBusiness(Business $business, ?Closure $callback = null): mixed
{
    $context = app(TenantContext::class);

    if ($callback === null) {
        $context->setBusiness($business->id);

        return null;
    }

    return $context->runAs($business->id, $callback);
}

/**
 * Asserts a Money equals the given decimal amount and currency.
 */
function expectMoney(Money $actual, string $amount, string $currency): void
{
    expect($actual->getCurrency()->getCurrencyCode())->toBe($currency)
        ->and((string) $actual->getAmount())->toBe((string) money($amount, $currency)->getAmount());
}
