import { fractionDigits, money, type Money } from '@pos/core';

/** Parses "9.50" into minor units without a float; null when malformed. */
export function parseAmount(text: string, currency: string): Money | null {
    const digits = fractionDigits(currency);
    const match = /^\s*(\d{1,9})(?:[.,](\d+))?\s*$/.exec(text);

    if (match === null || (match[2] ?? '').length > digits) {
        return null;
    }

    const [, whole = '0', fraction = ''] = match;

    return money(
        currency,
        BigInt(whole) * 10n ** BigInt(digits) +
            BigInt(fraction.padEnd(digits, '0') || '0'),
    );
}
