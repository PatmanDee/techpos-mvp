<?php

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use App\Domain\Messaging\Fakes\FakeOneTimeCodeSender;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0005, ADR 0011: a forgotten password is reset with a one-time code sent
| to the phone. The answer never reveals whether a number has an account.
*/

beforeEach(function () {
    // Self sign-up is off by default (ADR 0015); these flows still need it.
    config(['pos.sign_up.open' => true]);
    $this->sender = new FakeOneTimeCodeSender;
    app()->instance(SendsOneTimeCodes::class, $this->sender);
    $this->user = User::factory()->create(['phone' => '+263772123456']);
});

function requestResetCode(string $phone = '0772123456'): ?string
{
    test()->post(route('password.code'), ['phone' => $phone]);

    return test()->sender->lastCodeFor(PhoneNumber::parse('0772123456'));
}

function resetPassword(array $overrides = []): TestResponse
{
    return test()->post(route('password.update'), array_merge([
        'phone' => '0772123456',
        'password' => 'a-new-long-password',
        'password_confirmation' => 'a-new-long-password',
    ], $overrides));
}

it('renders the forgot-password and reset screens', function () {
    $this->get(route('password.request'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/forgot-password'));

    $this->get(route('password.reset'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/reset-password'));
});

it('sends a password-reset code and moves on to the reset screen', function () {
    $this->post(route('password.code'), ['phone' => '077 212 3456'])
        ->assertRedirect(route('password.reset'));

    expect($this->sender->sent)->toHaveCount(1)
        ->and($this->sender->sent[0]['purpose'])->toBe(OneTimeCodePurpose::PasswordReset);

    $this->get(route('password.reset'))
        ->assertInertia(fn (Assert $page) => $page->where('phone', '077 212 3456'));
});

it('answers the same way for numbers with no back-office account, sending nothing', function (string $phone) {
    User::factory()->create(['phone' => '+263782000001', 'password' => null]);

    $this->post(route('password.code'), ['phone' => $phone])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('password.reset'));

    expect($this->sender->sent)->toBeEmpty();
})->with(['unknown' => '0779999999', 'PIN-only staff' => '0782000001', 'malformed' => 'not-a-phone']);

it('sets a new password with the right code, without signing in', function () {
    $code = requestResetCode();

    resetPassword(['code' => $code])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Hash::check('a-new-long-password', $this->user->refresh()->password))->toBeTrue();

    $this->post(route('login.store'), ['phone' => '0772123456', 'password' => 'a-new-long-password'])
        ->assertRedirect(route('dashboard'));
});

it('refuses a wrong code and keeps the old password', function () {
    $code = requestResetCode();

    resetPassword(['code' => $code === '000000' ? '000001' : '000000'])
        ->assertSessionHasErrors('code');

    expect(Hash::check('password', $this->user->refresh()->password))->toBeTrue();
});

it('accepts a code only once', function () {
    $code = requestResetCode();

    resetPassword(['code' => $code])->assertSessionHasNoErrors();
    resetPassword(['code' => $code, 'password' => 'another-long-password', 'password_confirmation' => 'another-long-password'])
        ->assertSessionHasErrors('code');

    expect(Hash::check('a-new-long-password', $this->user->refresh()->password))->toBeTrue();
});

it('does not use up the code when the new password is not acceptable', function () {
    $code = requestResetCode();

    resetPassword(['code' => $code, 'password_confirmation' => 'something-else'])
        ->assertSessionHasErrors('password');

    resetPassword(['code' => $code])->assertSessionHasNoErrors();
});

it('refuses a code sent for another purpose', function () {
    $this->post(route('register.store'), [
        'name' => 'New Person',
        'phone' => '0773000000',
        'password' => 'a-long-password',
        'password_confirmation' => 'a-long-password',
    ]);
    $this->post(route('logout'));

    resetPassword([
        'phone' => '0773000000',
        'code' => $this->sender->lastCodeFor(PhoneNumber::parse('0773000000')),
    ])->assertSessionHasErrors('code');
});

it('proves the phone, so an unverified account becomes verified', function () {
    $this->user->forceFill(['phone_verified_at' => null])->save();

    resetPassword(['code' => requestResetCode()])->assertSessionHasNoErrors();

    expect($this->user->refresh()->phone_verified_at)->not->toBeNull();
});

it('keeps two-factor authentication and signs out remembered browsers', function () {
    $user = User::factory()->withTwoFactor()->create(['phone' => '+263773111111']);
    $oldToken = $user->remember_token;

    $this->post(route('password.code'), ['phone' => '0773111111']);
    resetPassword([
        'phone' => '0773111111',
        'code' => $this->sender->lastCodeFor(PhoneNumber::parse('0773111111')),
    ])->assertSessionHasNoErrors();

    expect($user->refresh())
        ->two_factor_confirmed_at->not->toBeNull()
        ->remember_token->not->toBe($oldToken);
});

it('never gives PIN-only staff a password', function () {
    $staff = User::factory()->create(['phone' => '+263782000001', 'password' => null]);

    resetPassword(['phone' => '0782000001', 'code' => '123456'])->assertSessionHasErrors('code');

    expect($staff->refresh()->password)->toBeNull();
});
