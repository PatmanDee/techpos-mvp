<?php

use App\Models\User;
use Laravel\Fortify\Features;

/*
| ADR 0005: owners and managers sign in to the back office with phone number
| and password. Any common way of writing the number works.
*/

it('renders the login screen', function () {
    $this->get(route('login'))->assertOk();
});

it('signs in with phone and password', function (string $typed) {
    $user = User::factory()->create(['phone' => '+263772123456']);

    $this->post(route('login.store'), ['phone' => $typed, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
})->with(['+263772123456', '0772123456', '077 212 3456', '+263 77 212 3456']);

it('redirects users with two-factor enabled to the challenge', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    $user = User::factory()->withTwoFactor()->create(['phone' => '+263772123456']);

    $this->post(route('login.store'), ['phone' => '0772123456', 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $user->id);

    $this->assertGuest();
});

it('refuses a wrong password', function () {
    User::factory()->create(['phone' => '+263772123456']);

    $this->post(route('login.store'), ['phone' => '0772123456', 'password' => 'wrong-password'])
        ->assertSessionHasErrors('phone');

    $this->assertGuest();
});

it('refuses an unknown or malformed phone number without revealing which', function (string $phone) {
    $this->post(route('login.store'), ['phone' => $phone, 'password' => 'password'])
        ->assertSessionHasErrors('phone');

    $this->assertGuest();
})->with(['0779999999', 'not-a-phone']);

it('never signs in staff who only have a PIN (no password)', function (string $tried) {
    User::factory()->create(['phone' => '+263782000001', 'password' => null]);

    $this->post(route('login.store'), ['phone' => '0782000001', 'password' => $tried])
        ->assertSessionHasErrors();

    $this->assertGuest();
})->with(['', 'password', 'null']);

it('logs out', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('logout'))
        ->assertRedirect(route('home'));

    $this->assertGuest();
});

it('rate-limits login attempts per phone number, however it is written', function () {
    User::factory()->create(['phone' => '+263772123456']);
    $formats = ['0772123456', '+263772123456', '077 212 3456', '263772123456', '+263 77 212 3456'];

    foreach ($formats as $phone) {
        $this->post(route('login.store'), ['phone' => $phone, 'password' => 'wrong-password']);
    }

    $this->post(route('login.store'), ['phone' => '077-212-3456', 'password' => 'wrong-password'])
        ->assertTooManyRequests();
});
