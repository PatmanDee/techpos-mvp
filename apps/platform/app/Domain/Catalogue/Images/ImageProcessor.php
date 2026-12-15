<?php

namespace App\Domain\Catalogue\Images;

use GdImage;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes an uploaded product photo (PRD-01, ADR 0020) with GD: turned
 * upright from the camera's orientation tag, scaled down to fit 800 px and
 * 200 px (never up), and written as WebP. Re-encoding drops every other
 * byte of the upload, camera metadata and location included.
 */
final class ImageProcessor
{
    public const int FULL = 800;

    public const int THUMB = 200;

    private const int QUALITY = 82;

    /**
     * @param  int  $size  The full image fits a square of this many pixels.
     */
    public function process(string $contents, int $size = self::FULL): ProcessedImage
    {
        $source = @imagecreatefromstring($contents);

        if (! $source instanceof GdImage) {
            throw ValidationException::withMessages(['image' => __('Choose a JPEG, PNG or WebP photo.')]);
        }

        $source = $this->upright($source, $contents);
        $full = $this->fit($source, $size);
        $thumb = $this->fit($source, self::THUMB);

        return new ProcessedImage(
            full: $this->webp($full),
            thumb: $this->webp($thumb),
            width: imagesx($full),
            height: imagesy($full),
        );
    }

    /**
     * Phones store photos sideways with an EXIF orientation tag; JPEG only.
     */
    private function upright(GdImage $image, string $contents): GdImage
    {
        if (! str_starts_with($contents, "\xFF\xD8") || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($contents));
        $orientation = is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    /**
     * A copy that fits a square of `$max` pixels, keeping the proportions;
     * a smaller image keeps its size. Transparency is kept.
     */
    private function fit(GdImage $source, int $max): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $max / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($newWidth, $newHeight);

        if (! $target instanceof GdImage) {
            throw ValidationException::withMessages(['image' => __('This photo could not be read. Try another.')]);
        }

        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $target;
    }

    private function webp(GdImage $image): string
    {
        ob_start();
        imagewebp($image, null, self::QUALITY);

        return (string) ob_get_clean();
    }
}
