<?php

use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
| DEV-01, ADR 0013: before a phone is registered it must offer the
| businesses and stores to bind it to. Phone and password are checked;
| only businesses where the person may manage devices are listed.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['phone' => '+263772123456']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    inBusiness($this->business, fn () => Store::query()->create(['name' => 'Town branch', 'code' => 'TWN1']));
    app(TenantContext::class)->forget();
});

function options(array $body): TestResponse
{
    return test()->postJson('/api/v1/devices/register/options', $body);
}

it('lists the businesses and stores the person may register a device for', function () {
    createBusiness('Someone else\'s shop', 'OTH1');

    options(['phone' => '0772123456', 'password' => 'password'])
        ->assertOk()
        ->assertJsonCount(1, 'businesses')
        ->assertJsonPath('businesses.0.id', $this->business->id)
        ->assertJsonPath('businesses.0.name', 'Mbare Hardware')
        ->assertJsonPath('businesses.0.stores.0.code', 'MBR1')
        ->assertJsonPath('businesses.0.stores.1.code', 'TWN1')
        ->assertJsonPath('businesses.0.stores.0.counters.0.name', 'Till 1')
        ->assertJsonPath('second_factor', 'authenticator');
});

it('says when the second factor must be a code sent to the phone', function () {
    $this->owner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

    options(['phone' => '0772123456', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('second_factor', 'phone_code');
});

it('leaves out businesses where the person may not manage devices', function () {
    $cashier = inBusiness($this->business, function () {
        $membership = app(AddEmployee::class)->handle(Membership::query()->with('role')->sole(), 'Cashier', '0782000004', SystemRole::Cashier);
        $membership->user->forceFill(['password' => 'password'])->save();

        return $membership->user;
    });
    app(TenantContext::class)->forget();

    options(['phone' => $cashier->phone, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('businesses', []);
});

it('refuses a wrong password or an unknown number without saying which', function (array $body) {
    User::factory()->create(['phone' => '+263782000001', 'password' => null]);

    options($body)
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');
})->with([
    'wrong password' => [['phone' => '0772123456', 'password' => 'wrong']],
    'unknown number' => [['phone' => '0779999999', 'password' => 'password']],
    'PIN-only staff' => [['phone' => '0782000001', 'password' => 'password']],
]);

it('is rate-limited', function () {
    foreach (range(1, 10) as $n) {
        options(['phone' => '0772123456', 'password' => 'wrong']);
    }

    options(['phone' => '0772123456', 'password' => 'password'])->assertTooManyRequests();
});
