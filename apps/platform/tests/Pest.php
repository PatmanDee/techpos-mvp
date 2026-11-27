<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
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
 * Adds a person to a business with a system role, through the real action,
 * acting as the business's first owner. Leaves no business context set.
 */
function addMember(Business $business, User $person, SystemRole $role = SystemRole::Cashier): Membership
{
    $membership = inBusiness($business, function () use ($person, $role) {
        $owner = Membership::query()->with('role')->oldest()->firstOrFail();

        return app(AddEmployee::class)->handle($owner, $person->name, $person->phone, $role);
    });

    app(TenantContext::class)->forget();

    return $membership;
}

/**
 * Creates an active device in the business's first store (no token).
 */
function addDevice(Business $business, string $code = 'POS1', ?Store $store = null): Device
{
    return inBusiness($business, function () use ($code, $store) {
        return Device::query()->create([
            'store_id' => ($store ?? Store::query()->oldest()->firstOrFail())->id,
            'code' => $code,
            'name' => 'Till phone '.$code,
            'platform' => 'android',
            'app_version' => '1.0.0',
            'registered_by_user_id' => Membership::query()->oldest()->firstOrFail()->user_id,
        ]);
    });
}

/**
 * The one audit log entry with this action in the business.
 */
function audited(Business $business, string $action): AuditLogEntry
{
    return inBusiness($business, fn () => AuditLogEntry::query()->where('action', $action)->sole());
}

/**
 * Asserts a Money equals the given decimal amount and currency.
 */
function expectMoney(Money $actual, string $amount, string $currency): void
{
    expect($actual->getCurrency()->getCurrencyCode())->toBe($currency)
        ->and((string) $actual->getAmount())->toBe((string) money($amount, $currency)->getAmount());
}
