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

/**
 * One key on the Pay keypad: a digit, "." or "delete". Keeps the text a
 * valid amount for the currency: one point, no more decimals than the
 * currency has, at most 9 whole digits and no leading zeros.
 */
export function typeKey(text: string, key: string, currency: string): string {
    if (key === 'delete') {
        return text.slice(0, -1);
    }

    const [whole = '', fraction] = text.split('.');
    const digits = fractionDigits(currency);

    if (key === '.') {
        return fraction !== undefined || digits === 0
            ? text
            : `${whole === '' ? '0' : whole}.`;
    }

    if (!/^\d$/.test(key)) {
        return text;
    }

    if (fraction !== undefined) {
        return fraction.length >= digits ? text : `${text}${key}`;
    }

    if (whole === '0') {
        return key;
    }

    return whole.length >= 9 ? text : `${whole}${key}`;
}

/** An amount as the keypad types it: USD 12.50 becomes "12.50". */
export function keypadText(amount: Money): string {
    const digits = fractionDigits(amount.currency);
    const minor = BigInt(amount.minor);
    const sign = minor < 0n ? '-' : '';
    const size = minor < 0n ? -minor : minor;
    const scale = 10n ** BigInt(digits);
    const whole = (size / scale).toString();

    return digits === 0
        ? `${sign}${whole}`
        : `${sign}${whole}.${(size % scale).toString().padStart(digits, '0')}`;
}
