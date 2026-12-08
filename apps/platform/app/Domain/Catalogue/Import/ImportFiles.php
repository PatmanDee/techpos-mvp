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
    public static function disk(): Filesystem
    {
        $disk = config('pos.imports.disk');

        return Storage::disk(is_string($disk) ? $disk : 'local');
    }

    public static function keepDays(): int
    {
        $days = config('pos.imports.keep_days');

        return is_int($days) ? $days : 7;
    }
}
