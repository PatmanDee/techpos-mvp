<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0015: clients are added from the operator console after a demo, so
| public sign-up (ONB-01) is switched off by default. It is kept, behind
| POS_SIGN_UP_OPEN, for the Free plan later.
*/

it('closes sign-up by default', function () {
    $this->get(route('register'))->assertNotFound();

    $this->post(route('register.store'), [
        'name' => 'Someone',
        'phone' => '0772000888',
        'password' => 'Correct-Horse-9',
        'password_confirmation' => 'Correct-Horse-9',
    ])->assertNotFound();

    expect(User::query()->where('phone', '+263772000888')->exists())->toBeFalse();
});

it('tells the login page whether sign-up is open', function (bool $open) {
    config(['pos.sign_up.open' => $open]);

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('canRegister', $open));
})->with([true, false]);

it('opens sign-up when switched on', function () {
    config(['pos.sign_up.open' => true]);

    $this->get(route('register'))->assertOk();
});
