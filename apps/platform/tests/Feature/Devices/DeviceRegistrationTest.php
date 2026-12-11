<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Actions\SetPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Identity\SystemRole;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use App\Domain\Messaging\Fakes\FakeOneTimeCodeSender;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

/*
| DEV-01 to DEV-03, ADR 0005: the owner (or a manager allowed to manage
| devices) signs the POS app in once with phone + password + a second
| factor, binding it to a store. The device then uses its own token.
*/

beforeEach(function () {
    $this->sender = new FakeOneTimeCodeSender;
    app()->instance(SendsOneTimeCodes::class, $this->sender);

    $this->google2fa = new Google2FA;
    $this->secret = $this->google2fa->generateSecretKey();

    $this->owner = User::factory()->create([
        'phone' => '+263772123456',
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one', 'recovery-two'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->store = inBusiness($this->business, fn () => Store::query()->sole());

    app(TenantContext::class)->forget();
});

function registration(array $overrides = []): array
{
    return array_merge([
        'phone' => '0772123456',
        'password' => 'password',
        'code' => test()->google2fa->getCurrentOtp(test()->secret),
        'business_id' => test()->business->id,
        'store_id' => test()->store->id,
        'name' => 'Samsung A05',
        'platform' => 'android',
        'app_version' => '1.0.0',
    ], $overrides);
}

it('registers a device and returns its token and receipt prefix', function () {
    $response = $this->postJson('/api/v1/devices/register', registration())
        ->assertCreated()
        ->assertJsonPath('device.code', 'POS1')
        ->assertJsonPath('device.receipt_prefix', 'HRE1-POS1')
        ->assertJsonPath('business.id', $this->business->id);

    $this->withToken($response->json('token'))
        ->getJson('/api/v1/device')
        ->assertOk()
        ->assertJsonPath('device.id', $response->json('device.id'))
        ->assertJsonPath('business.id', $this->business->id);
});

it('numbers devices so every receipt prefix is unique', function () {
    $first = $this->postJson('/api/v1/devices/register', registration())->json('device.receipt_prefix');
    // An authenticator code cannot be reused, so the second sign-in uses a recovery code.
    $second = $this->postJson('/api/v1/devices/register', registration(['code' => 'recovery-one']))->json('device.receipt_prefix');

    expect([$first, $second])->toBe(['HRE1-POS1', 'HRE1-POS2']);
});

it('audits the registration', function () {
    $this->postJson('/api/v1/devices/register', registration())->assertCreated();

    inBusiness($this->business);
    expect(AuditLogEntry::query()->where('action', 'device.registered')->sole()->actor_user_id)->toBe($this->owner->id);
});

it('accepts a recovery code once instead of the authenticator code', function () {
    $this->postJson('/api/v1/devices/register', registration(['code' => 'recovery-one']))->assertCreated();
    $this->postJson('/api/v1/devices/register', registration(['code' => 'recovery-one']))->assertUnprocessable();
});

it('refuses a missing or wrong second factor', function (?string $code) {
    $this->postJson('/api/v1/devices/register', registration(['code' => $code]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.code.0', fn ($m) => is_string($m));

    expect(inBusiness($this->business, fn () => Device::query()->count()))->toBe(0);
})->with([null, '000000']);

it('refuses a wrong password or unknown phone without saying which', function (array $overrides) {
    $this->postJson('/api/v1/devices/register', registration($overrides))
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');
})->with([[['password' => 'wrong']], [['phone' => '0779999999']]]);

it('refuses someone who is not a member of the business', function () {
    $outsiderSecret = $this->google2fa->generateSecretKey();
    User::factory()->create([
        'phone' => '+263778888888',
        'two_factor_secret' => encrypt($outsiderSecret),
        'two_factor_confirmed_at' => now(),
    ]);

    $this->postJson('/api/v1/devices/register', registration([
        'phone' => '0778888888',
        'code' => $this->google2fa->getCurrentOtp($outsiderSecret),
    ]))->assertForbidden();
});

it('refuses a store from another business', function () {
    $other = createBusiness('Shop B', 'BYO1');
    $otherStore = inBusiness($other, fn () => Store::query()->sole());
    app(TenantContext::class)->forget();

    $this->postJson('/api/v1/devices/register', registration(['store_id' => $otherStore->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('store_id');
});

it('lets a manager without an authenticator app register with a code sent to their phone', function () {
    $manager = inBusiness($this->business, function () {
        $owner = Membership::query()->sole();
        $membership = app(AddEmployee::class)->handle($owner, 'Manager', '0782000003', SystemRole::Manager);
        $membership->user->forceFill(['password' => 'password'])->save();

        return $membership->user;
    });
    app(TenantContext::class)->forget();

    $this->postJson('/api/v1/devices/register/code', ['phone' => '0782000003'])->assertAccepted();
    $code = $this->sender->lastCodeFor(PhoneNumber::parse($manager->phone));

    $this->postJson('/api/v1/devices/register', registration(['phone' => '0782000003', 'code' => $code]))
        ->assertCreated();
});

it('does not let a cashier register devices', function () {
    inBusiness($this->business, function () {
        $owner = Membership::query()->sole();
        $membership = app(AddEmployee::class)->handle($owner, 'Cashier', '0782000004', SystemRole::Cashier);
        $membership->user->forceFill(['password' => 'password'])->save();
    });
    app(TenantContext::class)->forget();

    $this->postJson('/api/v1/devices/register/code', ['phone' => '0782000004'])->assertAccepted();
    $code = $this->sender->lastCodeFor(PhoneNumber::parse('0782000004'));

    $this->postJson('/api/v1/devices/register', registration(['phone' => '0782000004', 'code' => $code]))
        ->assertForbidden();
});

it('does not reveal whether a phone number exists when requesting a code', function () {
    $this->postJson('/api/v1/devices/register/code', ['phone' => '0779999999'])->assertAccepted();

    expect($this->sender->sent)->toBe([]);
});

describe('remote deactivation (DEV-02)', function () {
    beforeEach(function () {
        $registered = $this->postJson('/api/v1/devices/register', registration());
        $this->deviceId = $registered->json('device.id');
        $this->token = $registered->json('token');

        $this->ownerMembership = inBusiness($this->business, function () {
            $membership = Membership::query()->sole();
            app(SetPin::class)->handle($membership, $membership, '4821');

            return $membership;
        });
        app(TenantContext::class)->forget();
    });

    it('deactivates a device with the owner\'s PIN, after which its token stops working', function () {
        $this->withToken($this->token)
            ->postJson("/api/v1/devices/{$this->deviceId}/deactivate", ['membership_id' => $this->ownerMembership->id, 'pin' => '4821'])
            ->assertOk()
            ->assertJsonPath('device.status', 'deactivated');

        app('auth')->forgetGuards();

        $this->withToken($this->token)->getJson('/api/v1/device')->assertUnauthorized();
    });

    it('refuses a wrong PIN and audits the failed attempt', function () {
        $this->withToken($this->token)
            ->postJson("/api/v1/devices/{$this->deviceId}/deactivate", ['membership_id' => $this->ownerMembership->id, 'pin' => '9999'])
            ->assertForbidden();

        inBusiness($this->business);
        expect(AuditLogEntry::query()->where('action', 'pin.failed')->count())->toBe(1)
            ->and(Device::query()->find($this->deviceId)->status)->toBe('active');
    });

    it('cannot reach a device in another business', function () {
        $otherOwner = User::factory()->create();
        $other = createBusiness('Shop B', 'BYO1', $otherOwner);
        $otherDevice = inBusiness($other, fn () => Device::query()->create([
            'store_id' => Store::query()->sole()->id,
            'code' => 'POS1',
            'name' => 'Victim',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'registered_by_user_id' => $otherOwner->id,
        ]));
        app(TenantContext::class)->forget();

        $this->withToken($this->token)
            ->postJson("/api/v1/devices/{$otherDevice->id}/deactivate", ['membership_id' => $this->ownerMembership->id, 'pin' => '4821'])
            ->assertNotFound();

        expect(inBusiness($other, fn () => $otherDevice->fresh()->status))->toBe('active');
    });
});

it('refuses an archived store or counter', function () {
    $counter = inBusiness($this->business, function () {
        $counter = Counter::query()->create(['store_id' => $this->store->id, 'name' => 'Old till']);
        $counter->forceFill(['archived_at' => now()])->save();

        return $counter;
    });

    $this->postJson('/api/v1/devices/register', registration(['counter_id' => $counter->id]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.counter_id.0', 'Choose a counter in this store.');

    $branch = inBusiness($this->business, fn () => tap(
        Store::query()->create(['name' => 'Closed', 'code' => 'CLS1']),
        fn (Store $store) => $store->forceFill(['archived_at' => now()])->save(),
    ));

    $this->postJson('/api/v1/devices/register', registration(['store_id' => $branch->id, 'code' => 'recovery-one']))
        ->assertUnprocessable();
});

/*
| ADR 0016: the plan limits devices, and a suspended business registers
| none. Deactivated devices do not count.
*/
it('refuses a device beyond the plan\'s limit, and counts only active ones', function () {
    setLicence($this->business, ['plan_id' => plan('free')->id]);

    $this->postJson('/api/v1/devices/register', registration())->assertCreated();

    app('auth')->forgetGuards();
    app(TenantContext::class)->forget();
    $this->postJson('/api/v1/devices/register', registration(['code' => 'recovery-one']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('limit');

    inBusiness($this->business, fn () => Device::query()->update(['status' => Device::DEACTIVATED, 'deactivated_at' => now()]));
    app(TenantContext::class)->forget();

    $this->postJson('/api/v1/devices/register', registration(['code' => 'recovery-two']))->assertCreated();
});

it('registers no device while the business is suspended', function () {
    setLicence($this->business, ['suspended_at' => now()]);

    $this->postJson('/api/v1/devices/register', registration())
        ->assertForbidden()
        ->assertJsonPath('type', 'https://zimorbit.co.zw/problems/licence-suspended');

    expect(inBusiness($this->business, fn () => Device::query()->count()))->toBe(0);
});
