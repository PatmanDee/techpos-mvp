<?php

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;

/*
| Every API request carries a request id into the log context (structured
| logs: request_id now; business_id and device_id are added in Stage 2).
*/

beforeEach(function () {
    Route::middleware('api')->get('/api/v1/_test/context', fn () => [
        'request_id' => Context::get('request_id'),
        'app_platform' => Context::get('app_platform'),
        'app_version' => Context::get('app_version'),
    ]);
});

it('generates a request id, logs it and returns it', function () {
    $response = $this->getJson('/api/v1/_test/context')->assertOk();

    $id = $response->headers->get('X-Request-Id');

    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->and($response->json('request_id'))->toBe($id);
});

it('keeps a well-formed request id sent by the client', function () {
    $this->getJson('/api/v1/_test/context', ['X-Request-Id' => 'device-abc-123'])
        ->assertHeader('X-Request-Id', 'device-abc-123')
        ->assertJson(['request_id' => 'device-abc-123']);
});

it('replaces a malformed client request id', function (string $bad) {
    $response = $this->getJson('/api/v1/_test/context', ['X-Request-Id' => $bad]);

    expect($response->headers->get('X-Request-Id'))->not->toBe($bad)
        ->and($response->json('request_id'))->toBe($response->headers->get('X-Request-Id'));
})->with([
    'too long' => str_repeat('a', 65),
    'log injection' => "abc\ninjected",
    'spaces' => 'has spaces',
]);

it('adds the app platform and version to the log context', function () {
    $this->getJson('/api/v1/_test/context', [
        'X-App-Platform' => 'android',
        'X-App-Version' => '1.4.2',
    ])->assertJson(['app_platform' => 'android', 'app_version' => '1.4.2']);
});
