<?php

use App\Domain\Identity\SystemRole;
use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Browser errors render the back office's own error page (Sneat style) instead
| of Laravel's default; API errors stay RFC 9457 problem documents (ADR 0007).
*/

beforeEach(function () {
    Route::middleware('web')->prefix('_test/errors')->group(function () {
        Route::get('/boom', fn () => throw new RuntimeException('secret internals'));
        Route::get('/down', fn () => abort(503));
        Route::post('/expired', fn () => throw new TokenMismatchException);
    });
});

it('renders the not found page for an unknown address', function () {
    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', 404)
            ->where('title', __('backoffice.errors.not_found.title'))
            ->where('message', __('backoffice.errors.not_found.message'))
            ->where('home', __('backoffice.errors.home')));
});

it('renders the not found page for a signed-in person too', function () {
    $this->actingAs(User::factory()->create())
        ->get('/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('error')->where('status', 404));
});

it('renders the forbidden page when a person may not open a page', function () {
    $business = createBusiness();
    $manager = User::factory()->create();
    addMember($business, $manager, SystemRole::Manager);

    $this->actingAs($manager)
        ->get(route('business.details.edit'))
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', 403)
            ->where('title', __('backoffice.errors.forbidden.title')));
});

it('renders the server error page without internals when debug is off', function () {
    config(['app.debug' => false]);

    $response = $this->get('/_test/errors/boom')
        ->assertStatus(500)
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', 500)
            ->where('title', __('backoffice.errors.server_error.title')));

    expect($response->getContent())->not->toContain('secret internals');
});

it('keeps the detailed error screen while debugging', function () {
    config(['app.debug' => true]);

    $response = $this->get('/_test/errors/boom')->assertStatus(500);

    expect($response->headers->get('X-Inertia'))->toBeNull()
        ->and($response->getContent())->not->toContain('"component":"error"');
});

it('renders the unavailable page during maintenance', function () {
    $this->get('/_test/errors/down')
        ->assertStatus(503)
        ->assertInertia(fn (Assert $page) => $page
            ->component('error')
            ->where('status', 503)
            ->where('title', __('backoffice.errors.unavailable.title')));
});

it('sends an expired form back with a message instead of an error page', function () {
    $this->from('/login')
        ->post('/_test/errors/expired')
        ->assertRedirect('/login');
});

it('leaves API errors as problem documents', function () {
    $this->getJson('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('leaves JSON requests to web routes as JSON', function () {
    $this->getJson('/no-such-page')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
});
