<?php

namespace App\Domain\Expenses\Photos;

use App\Domain\Catalogue\Images\ImageProcessor;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Photos of expense receipts (EXP-01, ADR 0035), re-encoded as WebP, which
 * drops the camera's details and location, and kept on a private disk
 * (`pos.receipts.disk`). They are only served through the back office,
 * after the policy, never at a public URL.
 */
final readonly class ReceiptPhotos
{
    /** Large enough to read a long receipt. */
    private const int SIZE = 1600;

    public function __construct(private ImageProcessor $processor) {}

    public static function disk(): Filesystem
    {
        return Storage::disk(config()->string('pos.receipts.disk'));
    }

    /**
     * Stores the photo and returns its path.
     */
    public function store(string $businessId, string $expenseId, string $contents): string
    {
        $path = "expense-receipts/{$businessId}/{$expenseId}.webp";
        self::disk()->put($path, $this->processor->process($contents, self::SIZE)->full);

        return $path;
    }

    public function delete(string $path): void
    {
        self::disk()->delete($path);
    }
}
