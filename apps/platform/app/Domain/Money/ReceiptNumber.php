<?php

namespace App\Domain\Money;

use InvalidArgumentException;

/**
 * Receipt numbers (RCP-06, spec 7.3): the device prefix plus a per-device
 * sequence, e.g. HRE1-POS2-000153, unique without connectivity.
 */
final class ReceiptNumber
{
    private const string PREFIX = '[A-Z0-9]{1,8}(?:-[A-Z0-9]{1,8})*';

    public static function format(string $devicePrefix, int $sequence): string
    {
        if (preg_match('/^'.self::PREFIX.'$/D', $devicePrefix) !== 1) {
            throw new InvalidArgumentException("Invalid device prefix [{$devicePrefix}].");
        }

        if ($sequence < 1) {
            throw new InvalidArgumentException('A receipt sequence starts at 1.');
        }

        return sprintf('%s-%06d', $devicePrefix, $sequence);
    }

    /**
     * @return array{prefix: string, sequence: int}
     */
    public static function parse(string $receiptNumber): array
    {
        if (preg_match('/^('.self::PREFIX.')-(\d{6,})$/D', $receiptNumber, $m) !== 1) {
            throw new InvalidArgumentException("Invalid receipt number [{$receiptNumber}].");
        }

        $sequence = (int) $m[2];

        if ($sequence < 1) {
            throw new InvalidArgumentException("Invalid receipt number [{$receiptNumber}].");
        }

        return ['prefix' => $m[1], 'sequence' => $sequence];
    }
}
