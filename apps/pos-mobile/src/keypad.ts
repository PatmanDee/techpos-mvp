/**
 * The keypads' layout (ADR 0025 slice 5): digits in a 3 × 4 grid with the
 * point (or 00), 0 and delete on the bottom row. What a key does to the
 * text stays in typeKey (amount.ts), typeQuantity and typePercent
 * (quantity.ts); this file never changes it.
 */
export type PadKey =
    | '1'
    | '2'
    | '3'
    | '4'
    | '5'
    | '6'
    | '7'
    | '8'
    | '9'
    | '0'
    | '.'
    | '00'
    | 'delete';

const DIGITS = ['1', '2', '3', '4', '5', '6', '7', '8', '9'] as const;

/** The point when the field takes decimals, otherwise 00. */
export function padKeys(decimal: boolean): PadKey[] {
    return [...DIGITS, decimal ? '.' : '00', '0', 'delete'];
}

/** One key through the field's own rule; 00 is two presses of 0. */
export function pressKey(
    type: (text: string, key: string) => string,
    text: string,
    key: string,
): string {
    return key === '00' ? type(type(text, '0'), '0') : type(text, key);
}

/** The typed text as the display shows it: nothing yet reads 0. */
export function amountText(text: string): string {
    return text === '' ? '0' : text;
}
