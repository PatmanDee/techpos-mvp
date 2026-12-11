<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

/*
| ADR 0007: every API error is an RFC 9457 problem document.
*/

beforeEach(function () {
    Route::middleware('api')->prefix('api/v1/_test')->group(function () {
        Route::get('/boom', fn () => throw new RuntimeException('secret internals'));
        Route::get('/forbidden', fn () => throw new AuthorizationException);
        Route::get('/invalid', fn () => throw ValidationException::withMessages([
            'phone' => 'The phone field is required.',
        ]));
        Route::get('/guarded', fn () => 'never')->middleware('auth:sanctum');
    });
});

it('returns 404 as a problem document', function () {
    $this->getJson('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404]);
});

it('returns 401 as a problem document when unauthenticated', function () {
    $this->getJson('/api/v1/_test/guarded')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['title' => 'Unauthorized', 'status' => 401]);
});

it('returns 403 as a problem document', function () {
    $this->getJson('/api/v1/_test/forbidden')
        ->assertForbidden()
        ->assertJson(['title' => 'Forbidden', 'status' => 403]);
});

it('returns validation errors as a 422 problem document with field errors', function () {
    $this->getJson('/api/v1/_test/invalid')
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson([
            'type' => 'https://zimorbit.co.zw/problems/validation',
            'title' => 'The given data was invalid.',
            'status' => 422,
            'errors' => ['phone' => ['The phone field is required.']],
        ]);
});

it('hides internal error details when debug is off', function () {
    config(['app.debug' => false]);

    $response = $this->getJson('/api/v1/_test/boom')
        ->assertStatus(500)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['title' => 'Internal Server Error', 'status' => 500]);

    expect($response->getContent())->not->toContain('secret internals');
});

it('includes the request id in every problem document', function () {
    $response = $this->getJson('/api/v1/does-not-exist');

    expect($response->json('request_id'))
        ->toBeString()
        ->toBe($response->headers->get('X-Request-Id'));
});

it('leaves web pages as normal HTML errors', function () {
    $this->get('/does-not-exist')
        ->assertNotFound()
        ->assertHeaderMissing('X-Request-Id');
});
