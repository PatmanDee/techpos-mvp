<?php

use App\Models\User;

/*
| ONB-01: sign up with a phone number; email optional. (OTP verification of
| the phone is added with the messaging interface in this stage.)
*/

// Self sign-up is off by default (ADR 0015); these tests switch it on.
beforeEach(function () {
    config(['pos.sign_up.open' => true]);
});

it('renders the registration screen', function () {
    $this->get(route('register'))->assertOk();
});

it('registers with name, phone and password, storing the phone in E.164', function () {
    $this->post(route('register.store'), [
        'name' => 'Tendai Moyo',
        'phone' => '077 212 3456',
        'password' => 'a-long-password',
        'password_confirmation' => 'a-long-password',
    ])->assertRedirect(route('dashboard'));

    $this->assertAuthenticated();
    expect(User::query()->sole())
        ->phone->toBe('+263772123456')
        ->email->toBeNull()
        ->id->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7/');
});

it('refuses a phone number that is already registered, in any format', function () {
    User::factory()->create(['phone' => '+263772123456']);

    $this->post(route('register.store'), [
        'name' => 'Someone Else',
        'phone' => '0772123456',
        'password' => 'a-long-password',
        'password_confirmation' => 'a-long-password',
    ])->assertSessionHasErrors('phone');

    expect(User::query()->count())->toBe(1);
});

it('refuses an invalid phone number', function () {
    $this->post(route('register.store'), [
        'name' => 'Tendai Moyo',
        'phone' => '0242123456',
        'password' => 'a-long-password',
        'password_confirmation' => 'a-long-password',
    ])->assertSessionHasErrors('phone');

    $this->assertGuest();
});
