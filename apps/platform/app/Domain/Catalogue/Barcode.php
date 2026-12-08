<?php

namespace App\Domain\Catalogue;

/**
 * Barcodes (PRD-01, ADR 0017): up to 64 letters, digits, dots or dashes. A
 * code of 8, 12, 13 or 14 digits is a GS1 number (EAN-8, UPC-A, EAN-13,
 * GTIN-14) and must have the right check digit: a scanner never reads a
 * mistyped one, so it could never be found at the till.
 */
final class Barcode
{
    public static function isValid(string $barcode): bool
    {
        if (preg_match('/^[A-Za-z0-9.\-]{1,64}$/D', $barcode) !== 1) {
            return false;
        }

        if (preg_match('/^\d+$/D', $barcode) === 1 && in_array(strlen($barcode), [8, 12, 13, 14], true)) {
            return self::checkDigit(substr($barcode, 0, -1)) === (int) substr($barcode, -1);
        }

        return true;
    }

    /**
     * A manufacturer's GS1 number, which the shared catalogue may hold
     * (MIG-01, ADR 0023). Restricted circulation numbers are a shop's own
     * or a scale's, the same digits meaning different things in different
     * shops: EAN-13 (and GTIN-14 after its indicator digit) starting with 2,
     * UPC-A starting with 2 or 4, EAN-8 starting with 0 or 2.
     */
    public static function isShareable(string $barcode): bool
    {
        if (preg_match('/^(\d{8}|\d{12,14})$/D', $barcode) !== 1 || ! self::isValid($barcode)) {
            return false;
        }

        $restricted = match (strlen($barcode)) {
            8 => ['0', '2'],
            12 => ['2', '4'],
            default => ['2'],
        };
        $first = strlen($barcode) === 14 ? $barcode[1] : $barcode[0];

        return ! in_array($first, $restricted, true);
    }

    /**
     * The GS1 check digit: weights 3 and 1 from the right.
     */
    private static function checkDigit(string $digits): int
    {
        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }
}
