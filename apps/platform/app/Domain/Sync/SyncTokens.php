<?php

namespace App\Domain\Sync;

use App\Domain\Devices\Models\Device;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Short-lived tokens for PowerSync (spec 9.2, ADR 0012), signed RS256 with
 * the key in config/pos.php. PowerSync checks them against the public key
 * served at /api/v1/sync/jwks; its sync rules read business_id from them.
 */
final class SyncTokens
{
    /**
     * @return array{token: string, expires_at: CarbonImmutable}
     */
    public function issue(Device $device): array
    {
        $now = CarbonImmutable::now();
        $expires = $now->addSeconds(config()->integer('pos.sync.token_ttl_seconds'));

        $token = JWT::encode([
            'iss' => config()->string('app.url'),
            'aud' => config()->string('pos.sync.audience'),
            'sub' => $device->id,
            'iat' => $now->getTimestamp(),
            'exp' => $expires->getTimestamp(),
            'business_id' => $device->business_id,
            'store_id' => $device->store_id,
        ], $this->privateKey(), 'RS256', $this->keyId());

        return ['token' => $token, 'expires_at' => $expires];
    }

    /**
     * The public half of the signing key, as a JSON Web Key Set.
     *
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(): array
    {
        $details = openssl_pkey_get_details($this->privateKey());

        if ($details === false || ! isset($details['rsa']) || ! is_array($details['rsa'])) {
            throw new SyncNotConfigured('The PowerSync signing key is not an RSA key.');
        }

        $rsa = $details['rsa'];

        return ['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => $this->keyId(),
            'n' => self::base64Url($rsa['n']),
            'e' => self::base64Url($rsa['e']),
        ]]];
    }

    private function privateKey(): OpenSSLAsymmetricKey
    {
        $pem = config('pos.sync.private_key');

        if (! is_string($pem) || $pem === '') {
            throw new SyncNotConfigured('POS_SYNC_PRIVATE_KEY is not set.');
        }

        $key = openssl_pkey_get_private(str_contains($pem, '-----BEGIN') ? $pem : (string) base64_decode($pem, true));

        if ($key === false) {
            throw new SyncNotConfigured('POS_SYNC_PRIVATE_KEY is not a valid private key.');
        }

        return $key;
    }

    private function keyId(): string
    {
        $kid = config('pos.sync.key_id');

        return is_string($kid) && $kid !== '' ? $kid : throw new SyncNotConfigured('POS_SYNC_KEY_ID is not set.');
    }

    private static function base64Url(mixed $bytes): string
    {
        if (! is_string($bytes)) {
            throw new RuntimeException('Unexpected RSA key component.');
        }

        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
