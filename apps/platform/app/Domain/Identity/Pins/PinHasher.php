<?php

namespace App\Domain\Identity\Pins;

use InvalidArgumentException;

/**
 * Two representations of a PIN (ADR 0005, ADR 0010):
 *
 * - lookup: a keyed HMAC of business + PIN, stored with a unique index so a
 *   PIN is unique within a business. It uses a server-side pepper and never
 *   leaves the server.
 * - hash: PBKDF2-SHA256 with a random salt, synced to registered devices
 *   inside the encrypted local database so a PIN can be checked offline.
 *   Format: pbkdf2_sha256$<iterations>$<salt base64>$<hash base64>.
 *
 * Four digits are always brute-forceable once a hash is stolen; the real
 * protection is SQLCipher with the key in the device keystore, escalating
 * lockout, and remote deactivation.
 */
final readonly class PinHasher
{
    private const string ALGORITHM = 'pbkdf2_sha256';

    private const int SALT_BYTES = 16;

    private const int HASH_BYTES = 32;

    /** @var positive-int */
    private int $iterations;

    public function __construct(
        int $iterations,
        private string $pepper,
    ) {
        if ($iterations < 1) {
            throw new InvalidArgumentException('PIN hashing needs at least one iteration.');
        }

        $this->iterations = $iterations;
    }

    public function hash(string $pin): string
    {
        $salt = random_bytes(self::SALT_BYTES);
        $hash = hash_pbkdf2('sha256', $pin, $salt, $this->iterations, self::HASH_BYTES, true);

        return implode('$', [self::ALGORITHM, $this->iterations, base64_encode($salt), base64_encode($hash)]);
    }

    public function verify(string $pin, string $stored): bool
    {
        $parts = explode('$', $stored);

        if (count($parts) !== 4 || $parts[0] !== self::ALGORITHM || ! ctype_digit($parts[1])) {
            return false;
        }

        $salt = base64_decode($parts[2], true);
        $expected = base64_decode($parts[3], true);

        $iterations = (int) $parts[1];

        if ($salt === false || $expected === false || $expected === '' || $iterations < 1) {
            return false;
        }

        $actual = hash_pbkdf2('sha256', $pin, $salt, $iterations, strlen($expected), true);

        return hash_equals($expected, $actual);
    }

    public function lookup(string $businessId, string $pin): string
    {
        return hash_hmac('sha256', $businessId.':'.$pin, $this->pepper);
    }
}
