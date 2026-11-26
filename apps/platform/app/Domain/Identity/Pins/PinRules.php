<?php

namespace App\Domain\Identity\Pins;

/**
 * ADR 0005: a PIN is exactly 4 ASCII digits. Only the most obvious PINs are
 * blocked: one repeated digit (1111), straight runs up or down (1234,
 * 4321) and repeated pairs (1212, 1122). Everything else is allowed, to
 * keep it simple for shop staff.
 */
final class PinRules
{
    /**
     * @return 'format'|'obvious'|null Null when the PIN is acceptable.
     */
    public static function problemWith(string $pin): ?string
    {
        if (preg_match('/^[0-9]{4}$/D', $pin) !== 1) {
            return 'format';
        }

        $d = array_map(intval(...), str_split($pin));

        $sameDigit = count(array_unique($d)) === 1;
        $ascending = $d[1] === $d[0] + 1 && $d[2] === $d[1] + 1 && $d[3] === $d[2] + 1;
        $descending = $d[1] === $d[0] - 1 && $d[2] === $d[1] - 1 && $d[3] === $d[2] - 1;
        $alternatingPair = $d[0] === $d[2] && $d[1] === $d[3];
        $doubledPairs = $d[0] === $d[1] && $d[2] === $d[3];

        return $sameDigit || $ascending || $descending || $alternatingPair || $doubledPairs ? 'obvious' : null;
    }
}
