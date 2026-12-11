<?php

/*
| ADR 0007: clients send X-App-Platform and X-App-Version. Below the
| configured minimum for the platform, the API answers 426 so the app can
| force an upgrade (after uploading its pending writes).
*/

beforeEach(function () {
    config([
        'pos.app_versions.minimum' => [
            'android' => '1.4.0',
            'ios' => '1.4.0',
            'web' => '1.0.0',
        ],
    ]);
});

it('accepts an app at or above the minimum version', function (string $version) {
    $this->getJson('/api/v1/health', ['X-App-Platform' => 'android', 'X-App-Version' => $version])
        ->assertOk();
})->with(['1.4.0', '1.4.1', '1.10.0', '2.0.0']);

it('asks an app below the minimum to upgrade', function (string $version) {
    $this->getJson('/api/v1/health', ['X-App-Platform' => 'android', 'X-App-Version' => $version])
        ->assertStatus(426)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson([
            'type' => 'https://zimorbit.co.zw/problems/upgrade-required',
            'status' => 426,
            'minimum_version' => '1.4.0',
            'platform' => 'android',
        ]);
})->with(['1.3.9', '1.0.0', '0.9.12']);

it('compares versions numerically, not as text', function () {
    config(['pos.app_versions.minimum.ios' => '1.9.0']);

    $this->getJson('/api/v1/health', ['X-App-Platform' => 'ios', 'X-App-Version' => '1.10.0'])
        ->assertOk();
});

it('lets requests without app headers through (back office, health probes)', function () {
    $this->getJson('/api/v1/health')->assertOk();
});

it('rejects a malformed version or unknown platform with 400', function (array $headers) {
    $this->getJson('/api/v1/health', $headers)
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 400]);
})->with([
    'bad version' => [['X-App-Platform' => 'android', 'X-App-Version' => 'latest']],
    'unknown platform' => [['X-App-Platform' => 'symbian', 'X-App-Version' => '1.4.0']],
    'version without platform' => [['X-App-Version' => '1.4.0']],
]);
