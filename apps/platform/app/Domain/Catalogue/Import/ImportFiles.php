<?php

namespace App\Domain\Catalogue\Import;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The private disk that holds uploaded product files (ADR 0022) until they
 * are imported or a week old.
 */
final class ImportFiles
{
    private const int DELETE_TRIES = 5;

    public static function disk(): Filesystem
    {
        $disk = config('pos.imports.disk');

        return Storage::disk(is_string($disk) ? $disk : 'local');
    }

    /**
     * Whether the file is gone. Windows refuses to delete a file another
     * program holds open (a virus scanner, a backup), mostly for a moment, so
     * it tries again. When this is false the caller keeps the path, and the
     * daily clean-up deletes the file later.
     */
    public static function delete(string $path): bool
    {
        for ($tries = 1; $tries <= self::DELETE_TRIES; $tries++) {
            if (self::disk()->delete($path)) {
                return true;
            }

            if ($tries < self::DELETE_TRIES) {
                usleep(50_000);
            }
        }

        return false;
    }

    public static function keepDays(): int
    {
        $days = config('pos.imports.keep_days');

        return is_int($days) ? $days : 7;
    }
}
