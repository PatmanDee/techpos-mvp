<?php

use Illuminate\Support\Facades\File;

/*
| ADR 0012: the PowerSync service config is generated from a template, with
| the public key of the sync signing key written in. Nothing secret goes in
| the file: database passwords stay in environment variables.
*/

beforeEach(function () {
    config([
        'pos.sync.private_key' => file_get_contents(base_path('tests/Fixtures/sync-test-key.pem')),
        'pos.sync.key_id' => 'test-key',
        'pos.sync.audience' => 'techpos-powersync',
    ]);

    $this->dir = storage_path('framework/testing/powersync-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    File::put("{$this->dir}/service.template.yaml", implode("\n", [
        'client_auth:',
        '  audience: {{AUDIENCE}}',
        '  jwks:',
        '    keys: {{JWKS_KEYS}}',
        'replication:',
        '  connections:',
        '    - uri: !env PS_SOURCE_URI',
        '',
    ]));
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('writes the service config with the public key and audience', function () {
    $this->artisan('pos:powersync-config', ['--dir' => $this->dir])
        ->expectsOutputToContain('service.yaml')
        ->assertSuccessful();

    $written = File::get("{$this->dir}/config/service.yaml");
    $keys = json_decode(trim(str($written)->between('keys: ', "\nreplication")), true);

    expect($written)
        ->toContain('audience: ["techpos-powersync"]')
        ->toContain('uri: !env PS_SOURCE_URI')
        ->not->toContain('PRIVATE KEY')
        ->and($keys)->toHaveCount(1)
        ->and($keys[0])->toMatchArray(['kty' => 'RSA', 'kid' => 'test-key', 'alg' => 'RS256'])
        ->and($keys[0])->not->toHaveKey('d');
});

it('fails clearly without a signing key', function () {
    config(['pos.sync.private_key' => null]);

    $this->artisan('pos:powersync-config', ['--dir' => $this->dir])
        ->expectsOutputToContain('POS_SYNC_PRIVATE_KEY')
        ->assertFailed();

    expect(File::exists("{$this->dir}/config/service.yaml"))->toBeFalse();
});
