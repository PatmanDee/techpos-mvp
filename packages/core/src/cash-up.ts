import { MoneyRuleViolation, money, negated, plus, type Money } from './money';

/**
 * Cash-up for a till's shift (SHF-01, SHF-02, SHF-04 to SHF-07, SHF-09,
 * ADR 0034). Mirrors App\Domain\Money\CashUp; both pass
 * test-vectors/cash-up.json.
 *
 * Every amount stays in its own currency: nothing is converted (ADR 0002).
 * Lists come back sorted by currency code.
 */

export type CountLine = { denomination: Money; quantity: number };

export type MethodTotal = { method: string; amount: Money };

function byCurrency(amounts: readonly Money[]): Money[] {
    const totals = new Map<string, Money>();

    for (const amount of amounts) {
        const total = totals.get(amount.currency);
        totals.set(
            amount.currency,
            total === undefined ? amount : plus(total, amount),
        );
    }

    return [...totals.keys()]
        .sort()
        .map((code) => totals.get(code) ?? money(code, 0));
}

/**
 * SHF-05: what was counted per currency, each note or coin times how many.
 * A loose amount is one line of quantity 1. A currency counted as none is
 * kept, at zero.
 */
export function cashCounted(lines: readonly CountLine[]): Money[] {
    return byCurrency(
        lines.map(({ denomination, quantity }) => {
            if (denomination.minor <= 0) {
                throw new MoneyRuleViolation(
                    'A note or coin is worth more than nothing.',
                );
            }

            if (!Number.isSafeInteger(quantity) || quantity < 0) {
                throw new MoneyRuleViolation('A count is never below zero.');
            }

            return money(denomination.currency, denomination.minor * quantity);
        }),
    );
}

/**
 * SHF-01, SHF-02, SHF-04: what should be in the drawer per currency: the
 * opening float plus every movement. It may be below zero.
 */
export function cashExpected(
    float: readonly Money[],
    movements: readonly Money[],
): Money[] {
    return byCurrency([...float, ...movements]);
}

/** SHF-06: counted less expected, per currency in either list. */
export function cashVariance(
    counted: readonly Money[],
    expected: readonly Money[],
): Money[] {
    return byCurrency([...counted, ...expected.map(negated)]);
}

/**
 * SHF-07: whether a difference needs a manager's approval and a reason:
 * short or over by strictly more than the threshold.
 */
export function overThreshold(variance: Money, threshold: Money): boolean {
    if (threshold.minor < 0) {
        throw new MoneyRuleViolation(
            'A variance threshold is never below zero.',
        );
    }

    if (variance.currency !== threshold.currency) {
        throw new MoneyRuleViolation(
            'A variance is compared with the threshold of its own currency.',
        );
    }

    return Math.abs(variance.minor) > threshold.minor;
}

/**
 * SHF-09: totals of the other ways of paying, per method and currency,
 * sorted by method then currency. A method that nets to zero is kept.
 */
export function byMethod(tenders: readonly MethodTotal[]): MethodTotal[] {
    const totals = new Map<string, MethodTotal>();

    for (const { method, amount } of tenders) {
        const key = `${method}\u0000${amount.currency}`;
        const total = totals.get(key);
        totals.set(key, {
            method,
            amount: total === undefined ? amount : plus(total.amount, amount),
        });
    }

    return [...totals.keys()].sort().flatMap((key) => {
        const total = totals.get(key);

        return total === undefined ? [] : [total];
    });
}
