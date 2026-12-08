<?php

namespace App\Domain\Catalogue\Shared;

/**
 * Names in the shared barcode catalogue (MIG-01, ADR 0023).
 *
 * Businesses agree on a barcode when the keys of their names match: lower
 * case, every character that is not a letter or digit made a space, spaces
 * collapsed, and a number joined to the unit after it, so "Coca-Cola 2 L"
 * and "coca cola (2l)" agree. Nothing cleverer: a near miss waits for an
 * operator rather than publishing a guess.
 */
final class SharedName
{
    public static function key(string $name): string
    {
        $key = mb_strtolower($name, 'UTF-8');
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $key);
        $key = (string) preg_replace('/(\p{N}) (?=\p{L})/u', '$1', trim($key));

        return $key;
    }

    /**
     * What a business suggests for a variant: the product name, then the
     * variant's name when it has one.
     */
    public static function forVariant(string $product, string $variant): string
    {
        return trim(trim($product).' '.trim($variant));
    }

    /**
     * The product name the form is prefilled with: the brand, the name and
     * the size, leaving out the brand or size when the name already has it.
     */
    public static function prefill(string $name, ?string $brand, ?string $size): string
    {
        $name = trim($name);
        $key = ' '.self::key($name).' ';

        if ($brand !== null && trim($brand) !== '' && ! str_contains($key, ' '.self::key($brand).' ')) {
            $name = trim($brand).' '.$name;
        }

        if ($size !== null && trim($size) !== '' && ! str_contains($key, ' '.self::key($size).' ')) {
            $name .= ' '.trim($size);
        }

        return $name;
    }
}
