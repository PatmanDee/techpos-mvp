<?php

namespace App\Domain\Tenancy;

use RuntimeException;

/**
 * An attempt to read or write outside the current business, or without one.
 * Always a programming error or an attack: never caught to carry on.
 */
final class CrossTenantAccess extends RuntimeException
{
    public static function missingContext(): self
    {
        return new self('No business context is set; tenant data cannot be written.');
    }

    public static function foreignWrite(string $model): self
    {
        return new self("Refused to write a [{$model}] that belongs to another business.");
    }

    public static function invalidId(string $id): self
    {
        return new self("[{$id}] is not a valid id.");
    }
}
