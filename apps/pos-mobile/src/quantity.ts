/**
 * Quantities are decimal strings with up to 3 places (ADR 0009), never
 * floats: items sold each take whole numbers, measured units up to 3
 * decimals (ADR 0020). Worked in thousandths as integers.
 */
const QUANTITY = /^(\d+)(?:\.(\d{1,3}))?$/;

export function thousandths(quantity: string): bigint {
    const match = QUANTITY.exec(quantity);

    if (match === null) {
        throw new RangeError(`[${quantity}] is not a quantity.`);
    }

    return (
        BigInt(match[1] ?? '0') * 1000n +
        BigInt((match[2] ?? '').padEnd(3, '0'))
    );
}

export function textOf(value: bigint): string {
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

    return next > 0n ? textOf(next) : null;
}

/** Sum of quantities, e.g. the items count on the cart bar. */
export function totalQuantity(quantities: readonly string[]): string {
    return textOf(quantities.reduce((sum, q) => sum + thousandths(q), 0n));
}

/** ADR 0020: items sold each take whole numbers; weights, volumes and lengths up to 3 decimals. */
export function allowsFractions(unit: string): boolean {
    return unit !== 'each';
}

/**
 * One key on the quantity keypad: a digit, "." or "delete". Keeps the text
 * a quantity: up to 6 whole digits, and up to 3 decimals only when the unit
 * takes them.
 */
export function typeQuantity(
    text: string,
    key: string,
    decimals: boolean,
): string {
    if (key === 'delete') {
        return text.slice(0, -1);
    }

    const [whole = '', fraction] = text.split('.');

    if (key === '.') {
        return !decimals || fraction !== undefined
            ? text
            : `${whole === '' ? '0' : whole}.`;
    }

    if (!/^\d$/.test(key)) {
        return text;
    }

    if (fraction !== undefined) {
        return fraction.length >= 3 ? text : `${text}${key}`;
    }

    if (whole === '0' || whole === '') {
        return key === '0' && whole === '' ? '' : key;
    }

    return whole.length >= 6 ? text : `${whole}${key}`;
}

/** A typed quantity as a quantity string, or null when it is not above zero. */
export function asQuantity(text: string): string | null {
    const clean = text.endsWith('.') ? text.slice(0, -1) : text;

    if (!QUANTITY.test(clean) || thousandths(clean) <= 0n) {
        return null;
    }

    return textOf(thousandths(clean));
}

/** One key on the percentage keypad: up to 100, with up to 2 decimals. */
export function typePercent(text: string, key: string): string {
    const next = typeQuantity(text, key, true);
    const [, fraction = ''] = next.split('.');

    if (fraction.length > 2) {
        return text;
    }

    const value = next.endsWith('.') ? next.slice(0, -1) : next;

    if (value === '') {
        return next;
    }

    // Nothing above 100, and no point after 100 itself.
    return thousandths(value) > 100_000n ||
        (next.endsWith('.') && thousandths(value) === 100_000n)
        ? text
        : next;
}
