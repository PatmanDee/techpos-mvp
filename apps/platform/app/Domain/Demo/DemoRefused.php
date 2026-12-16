<?php

namespace App\Domain\Demo;

use App\Support\Translation;
use DomainException;

/**
 * Why a business is not filled with demo data. Nothing was written.
 */
final class DemoRefused extends DomainException
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public static function because(string $reason, array $replace = []): self
    {
        return new self(Translation::line("demo.refused.{$reason}", $replace));
    }
}
