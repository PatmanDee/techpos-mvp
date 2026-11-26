<?php

use App\Support\AppVersion;

it('compares versions numerically', function (string $older, string $newer) {
    expect(AppVersion::parse($older)->isOlderThan(AppVersion::parse($newer)))->toBeTrue()
        ->and(AppVersion::parse($newer)->isOlderThan(AppVersion::parse($older)))->toBeFalse();
})->with([
    ['1.9.0', '1.10.0'],
    ['1.4.9', '1.5.0'],
    ['0.9.12', '1.0.0'],
    ['2.0.0', '2.0.1'],
]);

it('does not treat equal versions as older', function () {
    expect(AppVersion::parse('1.4.0')->isOlderThan(AppVersion::parse('1.4.0')))->toBeFalse();
});

it('accepts only MAJOR.MINOR.PATCH', function (string $version, bool $valid) {
    expect(AppVersion::isValid($version))->toBe($valid);
})->with([
    ['1.4.0', true],
    ['10.20.300', true],
    ['1.4', false],
    ['1.4.0-beta', false],
    ['01.4.0', false],
    ['latest', false],
    [' 1.4.0', false],
    ['1.4.0'.PHP_EOL, false],
]);

it('refuses to parse an invalid version', function () {
    AppVersion::parse('latest');
})->throws(InvalidArgumentException::class);
