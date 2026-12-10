import { money, type Money } from './money';

/**
 * Quick-cash buttons on the Pay screen (POS-08, ADR 0025 section 6).
 * Mirrors App\Domain\Money\QuickCash; both pass quick-cash.json.
 */

/**
 * The banknotes in use for each currency the till takes, in minor units.
 * Notes are national facts, the same for every shop, so they live here
 * rather than in business settings. A currency not listed gets the exact
 * amount only.
 */
export const BANKNOTES: Readonly<Record<string, readonly number[]>> = {
    USD: [100, 200, 500, 1000, 2000, 5000, 10000],
    ZWG: [100, 200, 500, 1000, 2000, 5000, 10000, 20000],
    ZAR: [1000, 2000, 5000, 10000, 20000],
};

/** A customer pays with at most this many of one note. */
const MOST_NOTES = 5;

/** How many notes are used, at least, when enough exist. */
const FEWEST_NOTES = 3;

/** Buttons after the exact amount. */
const SUGGESTIONS = 3;

/**
 * The exact amount, then up to three amounts a customer is likely to hand
 * over: the amount rounded up to a whole number of each note that could pay
 * it five or fewer at a time. When fewer than three notes qualify, the next
 * smaller ones are used too, up to three. Amounts are distinct and above the
 * exact one, smallest first.
 */
export function quickCash(amount: Money): Money[] {
    if (amount.minor <= 0) {
        return [];
    }

    const notes = [...(BANKNOTES[amount.currency] ?? [])].sort((a, b) => a - b);
    const due = BigInt(amount.minor);
    let first = notes.findIndex((note) => BigInt(note * MOST_NOTES) >= due);

    if (first === -1) {
        first = notes.length;
    }

    const used = notes.slice(
        Math.max(0, Math.min(first, notes.length - FEWEST_NOTES)),
    );
    const amounts = new Set<bigint>();

    for (const note of used) {
        const n = BigInt(note);
        const rounded = ((due + n - 1n) / n) * n;

        if (rounded > due) {
            amounts.add(rounded);
        }
    }

    const above = [...amounts]
        .sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))
        .slice(0, SUGGESTIONS);

    return [amount, ...above.map((minor) => money(amount.currency, minor))];
}
