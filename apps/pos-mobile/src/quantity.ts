/**
 * Quantities are decimal strings with up to 3 places (ADR 0009), never
 * floats: items sold each take whole numbers, measured units up to 3
 * decimals (ADR 0020). Worked in thousandths as integers.
 */
const QUANTITY = /^(\d+)(?:\.(\d{1,3}))?$/;

function thousandths(quantity: string): bigint {
    const match = QUANTITY.exec(quantity);

    if (match === null) {
        throw new RangeError(`[${quantity}] is not a quantity.`);
    }

    return (
        BigInt(match[1] ?? '0') * 1000n +
        BigInt((match[2] ?? '').padEnd(3, '0'))
    );
}

function text(value: bigint): string {
    const whole = value / 1000n;
    const fraction = (value % 1000n)
        .toString()
        .padStart(3, '0')
        .replace(/0+$/, '');

    return fraction === '' ? whole.toString() : `${whole}.${fraction}`;
}

/** Adds a whole number of units (the − / + steppers); null at zero or below. */
export function step(quantity: string, by: number): string | null {
    const next = thousandths(quantity) + BigInt(by) * 1000n;

    return next > 0n ? text(next) : null;
}

/** Sum of quantities, e.g. the items count on the cart bar. */
export function totalQuantity(quantities: readonly string[]): string {
    return text(quantities.reduce((sum, q) => sum + thousandths(q), 0n));
}
