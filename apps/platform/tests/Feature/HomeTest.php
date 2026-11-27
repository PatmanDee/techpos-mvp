<?php

use App\Models\User;

/*
| The platform has no public page of its own; the public website is
| apps/website. The root sends people to the back office or to sign in.
*/

it('sends guests from the root to the login page', function () {
    $this->get(route('home'))->assertRedirect(route('login'));
});

it('sends signed-in people from the root to the dashboard', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('home'))
        ->assertRedirect(route('dashboard'));
});
