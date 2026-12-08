<?php

namespace App\Domain\Catalogue\Actions;

use RuntimeException;

/**
 * An import row names an archived category (ADR 0022): the product is not
 * saved, and the row says so.
 */
final class CategoryArchived extends RuntimeException
{
    public function __construct(string $message, public readonly int $row)
    {
        parent::__construct($message);
    }
}
