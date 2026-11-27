<?php

namespace App\Domain\Sync;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Sync cannot run because its signing key is missing or wrong. Fails
 * closed: no token is better than a token nobody can verify.
 */
final class SyncNotConfigured extends ServiceUnavailableHttpException
{
    public function __construct(string $reason)
    {
        parent::__construct(null, $reason);
    }
}
