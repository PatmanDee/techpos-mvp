<?php

namespace App\Support\Http;

/**
 * An HTTP exception with its own problem type (RFC 9457, ADR 0007), so an
 * app can tell it apart from other errors with the same status.
 */
interface HasProblemType
{
    /**
     * The last part of the type URI, e.g. "licence-suspended".
     */
    public function problemType(): string;

    public function problemTitle(): string;
}
