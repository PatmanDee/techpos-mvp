<?php

use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use App\Domain\Messaging\Fakes\FakeOneTimeCodeSender;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ONB-01, ADR 0005, ADR 0011: signing up sends a one-time code to the phone.
| Until the code is entered, the back office is closed.
*/

beforeEach(function () {
    // Self sign-up is off by default (ADR 0015); these flows still need it.
    config(['pos.sign_up.open' => true]);
    $this->sender = new FakeOneTimeCodeSender;
    app()->instance(SendsOneTimeCodes::class, $this->sender);
});

function signUp(): User
{
    test()->post(route('register.store'), [
        'name' => 'Tendai Moyo',
        'phone' => '077 212 3456',
        'password' => 'a-long-password',
        'password_confirmation' => 'a-long-password',
    ]);

    return User::query()->sole();
}

function sentCode(): ?string
{
    return test()->sender->lastCodeFor(PhoneNumber::parse('0772123456'));
}

it('sends a sign-up code to the new phone number and leaves it unverified', function () {
    $user = signUp();

    expect($user->phone_verified_at)->toBeNull()
        ->and($this->sender->sent)->toHaveCount(1)
        ->and($this->sender->sent[0]['to'])->toBe('+263772123456')
        ->and($this->sender->sent[0]['purpose'])->toBe(OneTimeCodePurpose::SignUp);
});

it('sends unverified people to the verification page', function (string $route) {
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route($route))
        ->assertRedirect(route('phone.verify'));
})->with(['dashboard', 'profile.edit', 'onboarding.create', 'businesses.index']);

it('shows the verification page with the number masked', function () {
    $this->actingAs(User::factory()->unverified()->create(['phone' => '+263772123456']))
        ->get(route('phone.verify'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/verify-phone')
            ->where('phone', '+263******456'));
});

it('sends guests to the login page', function () {
    $this->get(route('phone.verify'))->assertRedirect(route('login'));
});

it('verifies the phone with the right code', function () {
    $user = signUp();

    $this->post(route('phone.verify.store'), ['code' => sentCode()])
        ->assertRedirect(route('dashboard'));

    expect($user->refresh()->phone_verified_at)->not->toBeNull();
});

it('refuses a wrong code', function () {
    $user = signUp();
    $wrong = sentCode() === '000000' ? '000001' : '000000';

    $this->post(route('phone.verify.store'), ['code' => $wrong])
        ->assertSessionHasErrors('code');

    expect($user->refresh()->phone_verified_at)->toBeNull();
});

it('sends a new code on request, and the old one stops working', function () {
    $user = signUp();
    $first = sentCode();

    $this->post(route('phone.verify.resend'))->assertSessionHasNoErrors();

    expect($this->sender->sent)->toHaveCount(2);

    if ($first !== sentCode()) {
        $this->post(route('phone.verify.store'), ['code' => $first])->assertSessionHasErrors('code');
    }

    $this->post(route('phone.verify.store'), ['code' => sentCode()])->assertRedirect(route('dashboard'));

    expect($user->refresh()->phone_verified_at)->not->toBeNull();
});

it('limits how many codes can be requested', function () {
    signUp();

    $this->post(route('phone.verify.resend'))->assertSessionHasNoErrors();
    $this->post(route('phone.verify.resend'))->assertSessionHasNoErrors();
    $this->post(route('phone.verify.resend'))->assertSessionHasErrors('code');

    expect($this->sender->sent)->toHaveCount(3);
});

it('has nothing to verify for a verified phone', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('phone.verify'))->assertRedirect(route('dashboard'));
    $this->post(route('phone.verify.resend'))->assertRedirect(route('dashboard'));

    expect($this->sender->sent)->toBeEmpty();
});
