<?php

use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Identity\Pins\PinRules;

/*
| ADR 0005: exactly 4 digits; the most obvious PINs are blocked. PINs are
| stored as a keyed lookup (server only, for uniqueness) and a salted
| PBKDF2 hash (synced to registered devices).
*/

it('accepts ordinary 4-digit PINs', function (string $pin) {
    expect(PinRules::problemWith($pin))->toBeNull();
})->with(['4821', '0371', '9054', '1357', '2019']);

it('blocks the most obvious PINs', function (string $pin) {
    expect(PinRules::problemWith($pin))->toBe('obvious');
})->with(['0000', '1111', '9999', '1234', '2345', '6789', '0123', '4321', '9876', '3210', '1212', '6969', '1122', '0011']);

it('requires exactly 4 digits', function (string $pin) {
    expect(PinRules::problemWith($pin))->toBe('format');
})->with(['123', '12345', '12a4', ' 4821', "4821\n", '٤٨٢١']);

it('hashes a PIN with PBKDF2 and a random salt, and verifies it', function () {
    $hasher = new PinHasher(iterations: 1000, pepper: 'test-pepper');

    $one = $hasher->hash('4821');
    $two = $hasher->hash('4821');

    expect($one)->toStartWith('pbkdf2_sha256$1000$')
        ->and($one)->not->toBe($two)
        ->and($hasher->verify('4821', $one))->toBeTrue()
        ->and($hasher->verify('4822', $one))->toBeFalse()
        ->and($hasher->verify('4821', 'garbage'))->toBeFalse();
});

it('derives a lookup that is unique per business and reveals nothing without the pepper', function () {
    $hasher = new PinHasher(iterations: 1000, pepper: 'test-pepper');

    expect($hasher->lookup('business-a', '4821'))->toBe($hasher->lookup('business-a', '4821'))
        ->and($hasher->lookup('business-a', '4821'))->not->toBe($hasher->lookup('business-b', '4821'))
        ->and($hasher->lookup('business-a', '4821'))->not->toBe((new PinHasher(1000, 'other-pepper'))->lookup('business-a', '4821'))
        ->and($hasher->lookup('business-a', '4821'))->toMatch('/^[0-9a-f]{64}$/');
});
