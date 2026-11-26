<?php

namespace App\Domain\Identity\OneTimeCodes;

use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class TooManyCodeRequests extends TooManyRequestsHttpException
{
    public function __construct(int $retryAfterSeconds)
    {
        parent::__construct($retryAfterSeconds, 'Too many codes requested. Please wait before asking again.');
    }
}
