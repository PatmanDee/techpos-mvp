<?php

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;

/*
| Spec 9.2, ADR 0012: a registered device gets a short-lived signed token
| for PowerSync, carrying its business and store. PowerSync checks it with
| the public key published at /api/v1/sync/jwks.
*/

beforeEach(function () {
    // A key made for these tests only; it signs nothing real.
    config([
        'pos.sync.private_key' => file_get_contents(base_path('tests/Fixtures/sync-test-key.pem')),
        'pos.sync.key_id' => 'test-key',
        'pos.sync.audience' => 'http://powersync.test',
        'pos.sync.token_ttl_seconds' => 600,
    ]);

    $owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $owner);

    [$this->device, $this->token] = inBusiness($this->business, function () {
        $device = Device::query()->create([
            'store_id' => Store::query()->sole()->id,
            'code' => 'POS1',
            'name' => 'Test phone',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'registered_by_user_id' => Membership::query()->sole()->user_id,
        ]);
        $token = $device->createToken('pos-device', ['device']);
        DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['business_id' => $device->business_id]);

        return [$device, $token->plainTextToken];
    });
    app(TenantContext::class)->forget();
});

it('issues a signed PowerSync token with the device, business and store', function () {
    $this->freezeTime();

    $response = $this->withToken($this->token)->postJson('/api/v1/sync/token')
        ->assertOk()
        ->assertJsonPath('expires_at', now()->addSeconds(600)->toIso8601ZuluString())
        ->assertJsonPath('endpoint', config('pos.sync.powersync_url'));

    $jwks = $this->getJson('/api/v1/sync/jwks')->assertOk()->json();
    $claims = JWT::decode($response->json('token'), JWK::parseKeySet($jwks, 'RS256'));

    expect($claims)
        ->sub->toBe($this->device->id)
        ->aud->toBe('http://powersync.test')
        ->business_id->toBe($this->business->id)
        ->store_id->toBe($this->device->store_id)
        ->exp->toBe(now()->addSeconds(600)->getTimestamp())
        ->and(JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $response->json('token'))[0]))->kid)->toBe('test-key');
});

it('publishes only the public key', function () {
    $jwks = $this->getJson('/api/v1/sync/jwks')->assertOk()->json();

    expect($jwks['keys'])->toHaveCount(1)
        ->and($jwks['keys'][0])->toMatchArray(['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test-key'])
        ->and($jwks['keys'][0])->not->toHaveKeys(['d', 'p', 'q', 'dp', 'dq', 'qi']);
});

it('needs an active device token', function () {
    $this->postJson('/api/v1/sync/token')->assertUnauthorized();
});

it('fails closed when no signing key is configured', function () {
    config(['pos.sync.private_key' => null]);

    $this->withToken($this->token)->postJson('/api/v1/sync/token')->assertServiceUnavailable();
});

/*
| ADR 0016: a suspended business's tills stop syncing. The token is refused
| with a problem document the app can show; in grace it is still issued.
*/
it('refuses a token once the business is suspended, and issues one in grace', function () {
    setLicence($this->business, ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'grace_days' => 7]);

    $this->travelTo(new DateTimeImmutable('2026-12-07 10:00', new DateTimeZone('Africa/Harare')));
    $this->withToken($this->token)->postJson('/api/v1/sync/token')->assertOk();

    $this->travelTo(new DateTimeImmutable('2026-12-08 10:00', new DateTimeZone('Africa/Harare')));
    app('auth')->forgetGuards();
    $this->withToken($this->token)->postJson('/api/v1/sync/token')
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', 'https://zimorbit.co.zw/problems/licence-suspended');
});
