<?php

use App\Models\User;

it('shows the profile page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('profile.edit'))
        ->assertOk();
});

it('updates the name and optional email', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'Test@Example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh())
        ->name->toBe('Test User')
        ->email->toBe('test@example.com');
});

it('allows clearing the email', function () {
    $user = User::factory()->create(['email' => 'old@example.com']);

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => $user->name, 'email' => ''])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->email)->toBeNull();
});

it('keeps emails unique regardless of case', function () {
    User::factory()->create(['email' => 'taken@example.com']);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => $user->name, 'email' => 'TAKEN@example.com'])
        ->assertSessionHasErrors('email');
});

it('does not change the phone number through the profile form', function () {
    $user = User::factory()->create(['phone' => '+263772123456']);

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => $user->name, 'phone' => '+263782222222']);

    expect($user->refresh()->phone)->toBe('+263772123456');
});

it('offers no way to delete an account (sales and the audit log refer to it)', function () {
    $this->actingAs(User::factory()->create())
        ->delete('/settings/profile', ['password' => 'password'])
        ->assertStatus(405);
});
