<?php

namespace App\Support;

/**
 * A translated line as a string, for validation messages and anything else
 * that needs one. Falls back to the key when the line is missing, so a
 * missing translation shows rather than breaks.
 */
final class Translation
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public static function line(string $key, array $replace = []): string
    {
        $line = __($key, $replace);

        return is_string($line) ? $line : $key;
    }
}
