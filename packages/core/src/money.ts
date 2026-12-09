import { Ratio } from './ratio';

/**
 * Money is integer minor units plus an ISO 4217 code (ADR 0002), exactly as
 * it travels in JSON and sits in the database. Never a float.
 */
export type Money = {
    readonly currency: string;
    readonly minor: number;
};

export class MoneyRuleViolation extends Error {
    override name = 'MoneyRuleViolation';
}

/**
 * Minor-unit digits of the currencies the product handles. A currency not
 * listed here is refused rather than guessed.
 */
const FRACTION_DIGITS: Readonly<Record<string, number>> = {
    USD: 2,
    ZWG: 2,
    ZAR: 2,
    BWP: 2,
    MZN: 2,
    ZMW: 2,
    EUR: 2,
    GBP: 2,
    CNY: 2,
};

export function fractionDigits(currency: string): number {
    const digits = FRACTION_DIGITS[currency];

    if (digits === undefined) {
        throw new RangeError(`[${currency}] is not a supported currency.`);
    }

    return digits;
}

export function money(currency: string, minor: number | bigint): Money {
    fractionDigits(currency);

    const value = typeof minor === 'bigint' ? Number(minor) : minor;

    if (!Number.isSafeInteger(value)) {
        throw new RangeError(
            `[${String(minor)}] is not a whole number of minor units.`,
        );
    }

    return { currency, minor: value };
}

export function zero(currency: string): Money {
    return money(currency, 0);
}

export function sameCurrency(a: Money, b: Money): void {
    if (a.currency !== b.currency) {
        throw new MoneyRuleViolation(
            `[${a.currency}] and [${b.currency}] cannot be combined.`,
        );
    }
}

export function plus(a: Money, b: Money): Money {
    sameCurrency(a, b);

    return money(a.currency, BigInt(a.minor) + BigInt(b.minor));
}

export function minus(a: Money, b: Money): Money {
    sameCurrency(a, b);

    return money(a.currency, BigInt(a.minor) - BigInt(b.minor));
}

export function negated(a: Money): Money {
    return money(a.currency, -BigInt(a.minor));
}

export function sum(currency: string, amounts: readonly Money[]): Money {
    return amounts.reduce(
        (total, amount) => plus(total, amount),
        zero(currency),
    );
}

export function compare(a: Money, b: Money): -1 | 0 | 1 {
    sameCurrency(a, b);

    return a.minor < b.minor ? -1 : a.minor > b.minor ? 1 : 0;
}

export function isEqual(a: Money, b: Money): boolean {
    return a.currency === b.currency && a.minor === b.minor;
}

/** The exact value in major units, for calculations that round later. */
export function exact(amount: Money): Ratio {
    return Ratio.of(amount.minor).dividedBy(
        10n ** BigInt(fractionDigits(amount.currency)),
    );
}

/** "USD 9.50", as tills and receipts show money (ADR 0025); never parse it back. */
export function format(amount: Money): string {
    const digits = fractionDigits(amount.currency);
    const negative = amount.minor < 0;
    const text = String(Math.abs(amount.minor)).padStart(digits + 1, '0');
    const major =
        digits === 0
            ? text
            : `${text.slice(0, -digits)}.${text.slice(-digits)}`;

    return `${amount.currency} ${negative ? '-' : ''}${major}`;
}
