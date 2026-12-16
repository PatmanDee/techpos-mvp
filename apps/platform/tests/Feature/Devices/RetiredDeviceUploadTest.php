<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Devices\Actions\DeactivateDevice;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

/*
| DEV-02, ADR 0006, ADR 0025 slice 19: a till retired in the back office
| still holds what it had not sent. Someone who may manage devices signs in
| on that till with phone, password and code, and gets a one-hour token
| that can only upload. What arrives is kept under the till that made it
| and flagged. The till itself stays retired.
*/

beforeEach(function () {
    $this->google2fa = new Google2FA;
    $this->secret = $this->google2fa->generateSecretKey();
    $this->owner = User::factory()->create([
        'phone' => '+263772123456',
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    app(TenantContext::class)->forget();
});

function retireTill(): void
{
    inBusiness(test()->business, fn () => app(DeactivateDevice::class)->handle(Membership::query()->with('role')->findOrFail(test()->ownerMembership->id), Device::query()->findOrFail(test()->device->id)));
    app('auth')->forgetGuards();
    app(TenantContext::class)->forget();
}

/** @param array<string, mixed> $overrides */
function recover(array $overrides = [], ?string $deviceId = null)
{
    app('auth')->forgetGuards();
    app(TenantContext::class)->forget();

    return test()->withHeaders(['Authorization' => ''])->postJson('/api/v1/devices/'.($deviceId ?? test()->device->id).'/recover', array_merge([
        'phone' => '0772123456',
        'password' => 'password',
        'code' => test()->google2fa->getCurrentOtp(test()->secret),
        'business_id' => test()->business->id,
    ], $overrides));
}

it('refuses a retired till\'s own token', function () {
    retireTill();

    upload(saleItems())->assertUnauthorized();
});

it('gives an upload-only token that keeps the sale under its till, flagged', function () {
    retireTill();
    $token = recover()->assertOk()->assertJsonStructure(['token', 'expires_at'])->json('token');

    $items = saleItems();
    upload($items, $token)->assertOk()->assertJsonFragment(['id' => $items[0]['id'], 'reason' => 'device_retired']);

    inBusiness($this->business, function () use ($items) {
        expect(Sale::query()->findOrFail($items[0]['id'])->device_id)->toBe($this->device->id)
            ->and(SaleFlag::query()->where('reason', 'device_retired')->count())->toBe(1)
            ->and(Device::query()->findOrFail($this->device->id)->isActive())->toBeFalse();
    });

    // Sending the same sale again changes nothing.
    upload($items, $token)->assertOk();
    expect(inBusiness($this->business, fn () => Sale::query()->count()))->toBe(1);
});

it('lets the recovery token do nothing but upload', function () {
    retireTill();
    $token = recover()->json('token');

    foreach ([['GET', '/api/v1/device'], ['POST', '/api/v1/sync/token'], ['POST', "/api/v1/devices/{$this->device->id}/deactivate"]] as [$method, $path]) {
        app('auth')->forgetGuards();
        $this->withToken($token)->json($method, $path)->assertUnauthorized();
    }
});

it('stops working after an hour, and when a newer one is made', function () {
    retireTill();
    $first = recover()->json('token');
    $second = recover(['code' => 'recovery-one'])->assertOk()->json('token');

    upload(saleItems(), $first)->assertUnauthorized();
    $this->travel(61)->minutes();
    upload(saleItems(), $second)->assertUnauthorized();
});

it('audits who recovered the till', function () {
    retireTill();
    recover()->assertOk();

    expect(audited($this->business, 'device.recovery_started')->actor_user_id)->toBe($this->owner->id);
});

it('refuses a wrong password or code', function () {
    retireTill();

    recover(['password' => 'wrong'])->assertUnauthorized();
    recover(['code' => '000000'])->assertUnprocessable();
    expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'device.recovery_started')->count()))->toBe(0);
});

it('refuses someone who may not manage devices', function () {
    $cashier = User::factory()->create([
        'phone' => '+263772999888',
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_confirmed_at' => now(),
    ]);
    addMember($this->business, $cashier);
    retireTill();

    recover(['phone' => '0772999888'])->assertForbidden();
});

it('is only for a retired till of that business', function () {
    recover()->assertUnprocessable();

    $other = createBusiness('Shop B', 'BYO1');
    $otherDevice = addDevice($other);
    // A one-time code works once, so the second try uses a recovery code.
    recover(['code' => 'recovery-one'], $otherDevice->id)->assertNotFound();
});
