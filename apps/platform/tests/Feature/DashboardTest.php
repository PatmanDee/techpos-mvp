<?php

use App\Models\User;

it('sends guests to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

it('shows the dashboard to someone signed in to a business', function () {
    $owner = User::factory()->withTwoFactor()->create();
    createBusiness('Shop', 'HRE1', $owner);

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertOk();
});
