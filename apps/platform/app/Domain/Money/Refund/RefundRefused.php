<?php

namespace App\Domain\Money\Refund;

use DomainException;

/**
 * A refund the money kernel will not work out, with the reason. The till
 * prevents these; the server flags an uploaded refund that hits one.
 */
final class RefundRefused extends DomainException
{
    public function __construct(public readonly RefundProblem $problem, string $message)
    {
        parent::__construct($message);
    }
}
