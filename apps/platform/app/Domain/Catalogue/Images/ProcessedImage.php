<?php

namespace App\Domain\Catalogue\Images;

/**
 * A product photo re-encoded as WebP (ADR 0020): the full image (at most
 * 800 px) with its size, and the thumbnail (at most 200 px).
 */
final readonly class ProcessedImage
{
    public function __construct(
        public string $full,
        public string $thumb,
        public int $width,
        public int $height,
    ) {}
}
