<?php

use App\Domain\Identity\Models\Membership;
use App\Domain\Platform\Models\PlatformAuditEntry;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0015: the operator console at /admin. Techpos staff are accounts with
| the platform-operator flag (set only from the command line) and must use
| 2FA. They see every client, add clients after a demo (business, first
| shop, owner) and hand the owner a first password that must be changed.
*/

function operator(): User
{
    return User::factory()->withTwoFactor()->create(['name' => 'Techpos Ops'])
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

beforeEach(function () {
    $this->operator = operator();
    $this->operator->save();
});

it('grants and revokes the operator flag only from the command line', function () {
    $user = User::factory()->create(['phone' => '+263772000777']);

    $this->artisan('pos:platform-operator', ['phone' => '0772000777'])->assertSuccessful();
    expect($user->fresh()->is_platform_operator)->toBeTrue();

    $this->artisan('pos:platform-operator', ['phone' => '0772000777', '--revoke' => true])->assertSuccessful();
    expect($user->fresh()->is_platform_operator)->toBeFalse();

    $this->artisan('pos:platform-operator', ['phone' => '0772999999'])->assertFailed();
});

it('never lets the flag be set through a web form', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => $user->name,
        'is_platform_operator' => true,
    ]);

    expect($user->fresh()->is_platform_operator)->toBeFalse();
});

it('hides the console from everyone else', function () {
    $owner = User::factory()->withTwoFactor()->create();
    createBusiness('Shop', 'HRE1', $owner);

    $this->get(route('admin.clients.index'))->assertRedirect(route('login'));
    $this->actingAs($owner)->get(route('admin.clients.index'))->assertNotFound();
});

it('sends an operator without 2FA to set it up first', function () {
    $this->operator->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

    $this->actingAs($this->operator)
        ->get(route('admin.clients.index'))
        ->assertRedirect(route('security.edit'));
});

it('lists every client with its owner, shops and devices', function () {
    $first = createBusiness('Mbare Hardware', 'MBR1', User::factory()->create(['name' => 'Tendai', 'phone' => '+263772100001']));
    createBusiness('Chipo Pharmacy', 'MUT1');
    addDevice($first);

    $this->actingAs($this->operator)
        ->get(route('admin.clients.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/clients/index')
            ->has('clients', 2)
            ->where('clients.0.name', 'Mbare Hardware')
            ->where('clients.0.owner.name', 'Tendai')
            ->where('clients.0.owner.phone', '+263772100001')
            ->where('clients.0.shops', 1)
            ->where('clients.0.devices', 1)
            ->where('clients.1.name', 'Chipo Pharmacy'));
});

it('reads across businesses, but never writes, with the operator setting', function () {
    $theirs = createBusiness('Theirs', 'OTH1');
    $context = app(TenantContext::class);

    expect(Business::query()->count())->toBe(0);

    $context->setPlatformOperator(true);
    expect(Business::query()->count())->toBe(1);

    // Row-level security hides the row from writes: nothing is updated.
    expect(DB::table('businesses')->where('id', $theirs->id)->update(['name' => 'Taken']))->toBe(0)
        ->and(Business::query()->find($theirs->id)->name)->toBe('Theirs');

    $context->forget();
    expect(Business::query()->count())->toBe(0);
});

it('adds a client: business, first shop and owner with a first password', function () {
    $response = $this->actingAs($this->operator)
        ->post(route('admin.clients.store'), newClient())
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $owner = User::query()->where('phone', '+263772555111')->sole();
    $businessId = basename((string) $response->headers->get('Location'));
    app(TenantContext::class)->setBusiness($businessId);
    $business = Business::query()->sole();
    $membership = Membership::query()->with('role')->sole();
    app(TenantContext::class)->forget();

    expect($membership->user_id)->toBe($owner->id)
        ->and($membership->role->isOwner())->toBeTrue();

    expect($owner)
        ->name->toBe('Chipo Dube')
        ->phone_verified_at->not->toBeNull()
        ->must_change_password->toBeTrue()
        ->first_password_expires_at->not->toBeNull()
        ->and($business->trading_name)->toBe('Chipo Pharmacy')
        ->and(inBusiness($business, fn () => Store::query()->sole()->code))->toBe('MUT1');

    $entry = PlatformAuditEntry::query()->where('action', 'client.created')->sole();
    expect($entry->operator_user_id)->toBe($this->operator->id)
        ->and($entry->business_id)->toBe($business->id)
        ->and(json_encode($entry->toArray()))->not->toContain('@Techpos#');
});

it('shows the first password once, in the @Techpos# format', function () {
    $response = $this->actingAs($this->operator)->post(route('admin.clients.store'), newClient());

    $this->get($response->headers->get('Location'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/clients/show')
            ->where('firstPassword.phone', '+263772555111')
            ->where('firstPassword.password', fn (string $password) => preg_match('/^@Techpos#\d{4}$/D', $password) === 1));

    $this->get($response->headers->get('Location'))
        ->assertInertia(fn (Assert $page) => $page->where('firstPassword', null));
});

it('refuses a client whose phone already has an account', function () {
    User::factory()->create(['phone' => '+263772555111']);

    $this->actingAs($this->operator)
        ->post(route('admin.clients.store'), newClient())
        ->assertSessionHasErrors('owner_phone');
});

it('makes the owner choose a password at first sign-in, then set up 2FA', function () {
    $response = $this->actingAs($this->operator)->post(route('admin.clients.store'), newClient());
    $password = $this->get($response->headers->get('Location'))->viewData('page')['props']['firstPassword']['password'];
    $this->post(route('logout'));

    $this->post(route('login.store'), ['phone' => '0772555111', 'password' => $password]);
    $this->assertAuthenticated();

    $this->get(route('dashboard'))->assertRedirect(route('password.choose'));
    $this->get(route('profile.edit'))->assertRedirect(route('password.choose'));

    $this->put(route('password.choose.update'), ['password' => $password, 'password_confirmation' => $password])
        ->assertSessionHasErrors('password');

    $this->put(route('password.choose.update'), ['password' => 'Mutare-Pharmacy-26', 'password_confirmation' => 'Mutare-Pharmacy-26'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));

    $owner = User::query()->where('phone', '+263772555111')->sole();
    expect($owner->must_change_password)->toBeFalse()->and($owner->first_password_expires_at)->toBeNull();

    // An owner still needs 2FA before the back office opens (ADR 0011), and is
    // not asked again for the password they have just chosen.
    $this->get(route('dashboard'))->assertRedirect(route('security.edit'));
    $this->get(route('security.edit'))->assertOk();
});

it('refuses a first password that has expired', function () {
    $response = $this->actingAs($this->operator)->post(route('admin.clients.store'), newClient());
    $password = $this->get($response->headers->get('Location'))->viewData('page')['props']['firstPassword']['password'];
    $this->post(route('logout'));

    User::query()->where('phone', '+263772555111')->update(['first_password_expires_at' => now()->subMinute()]);

    $this->post(route('login.store'), ['phone' => '0772555111', 'password' => $password])
        ->assertSessionHasErrors('phone');
    $this->assertGuest();
});

it('issues a new first password, which replaces the old one', function () {
    $response = $this->actingAs($this->operator)->post(route('admin.clients.store'), newClient());
    $show = $response->headers->get('Location');
    $old = $this->get($show)->viewData('page')['props']['firstPassword']['password'];
    $owner = User::query()->where('phone', '+263772555111')->sole();
    $businessId = basename($show);

    $this->post(route('admin.clients.first-password', $businessId))->assertRedirect($show);
    $new = $this->get($show)->viewData('page')['props']['firstPassword']['password'];

    expect($new)->not->toBe($old)
        ->and(password_verify($new, $owner->fresh()->password))->toBeTrue()
        ->and(PlatformAuditEntry::query()->where('action', 'client.first_password_issued')->count())->toBe(1);
});
