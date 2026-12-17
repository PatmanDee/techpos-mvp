<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Licensing\LicenceChange;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Models\Plan;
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

require_once __DIR__.'/Support/sync.php';
require_once __DIR__.'/Support/stock.php';
require_once __DIR__.'/Support/shifts.php';
require_once __DIR__.'/Support/expenses.php';
require_once __DIR__.'/Support/payments.php';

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
 * the system roles, one store and one counter, and a trial licence on the
 * given plan (ADR 0016). Tests default to the Business plan, so they are
 * not stopped by the Shop plan's one shop. Leaves no business context set.
 */
function createBusiness(string $name = 'Test Shop', string $storeCode = 'HRE1', ?User $owner = null, string $plan = 'business'): Business
{
    $business = app(CreateBusiness::class)->handle(
        $owner ?? User::factory()->create(),
        new NewBusiness(
            name: $name,
            businessType: BusinessType::General,
            storeName: 'Main shop',
            storeCode: $storeCode,
        ),
        LicenceTerms::trial(plan($plan)),
    );

    app(TenantContext::class)->forget();

    return $business;
}

/**
 * A seeded plan by its key: free, stock_only, shop or business.
 */
function plan(string $key): Plan
{
    return Plan::query()->where('key', $key)->firstOrFail();
}

/**
 * Writes the next version of a business's licence with some terms changed,
 * as an operator would (ADR 0016). Dates are Y-m-d strings.
 *
 * @param  array<string, mixed>  $changes
 */
function setLicence(Business $business, array $changes, LicenceChange $change = LicenceChange::Renewed): Licence
{
    $licence = inBusiness($business, function () use ($changes, $change) {
        $current = Licence::current() ?? throw new LogicException('No licence');

        return Licence::query()->create([
            'version' => $current->version + 1,
            'plan_id' => $current->plan_id,
            'add_ons' => $current->add_ons,
            'starts_on' => $current->starts_on->toDateString(),
            'ends_on' => $current->ends_on?->toDateString(),
            'grace_days' => $current->grace_days,
            'is_trial' => $current->is_trial,
            'suspended_at' => $current->suspended_at,
            'plan_price_minor' => $current->plan_price_minor,
            'add_on_prices' => $current->add_on_prices,
            'currency' => $current->currency,
            'change_type' => $change,
            ...$changes,
        ]);
    });

    app(TenantContext::class)->forget();

    return $licence;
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
        $owner = Membership::query()->with('role')->oldest()->oldest('id')->firstOrFail();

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
            // Shops made in the same second tie on created_at; the UUIDv7 id breaks it.
            'store_id' => ($store ?? Store::query()->oldest()->oldest('id')->firstOrFail())->id,
            'code' => $code,
            'name' => 'Till phone '.$code,
            'platform' => 'android',
            'app_version' => '1.0.0',
            'registered_by_user_id' => Membership::query()->oldest()->oldest('id')->firstOrFail()->user_id,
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

/**
 * A ZimOrbit operator with 2FA (ADR 0015). The flag is set but not saved:
 * call save() on it.
 */
function operator(): User
{
    return User::factory()->withTwoFactor()->create(['name' => 'ZimOrbit Ops'])
        ->forceFill(['is_platform_operator' => true]);
}

function newClient(array $overrides = []): array
{
    return array_merge([
        'business_name' => 'Chipo Pharmacy (Pvt) Ltd',
        'trading_name' => 'Chipo Pharmacy',
        'business_type' => 'pharmacy',
        'owner_name' => 'Chipo Dube',
        'owner_phone' => '0772 555 111',
        'shop_name' => 'Mutare',
        'shop_code' => 'mut1',
    ], $overrides);
}
