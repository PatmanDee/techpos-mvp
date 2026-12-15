import {
    cashCounted,
    cashExpected,
    cashVariance,
    format,
    money,
    MoneyRuleViolation,
    overThreshold,
    type ExchangeRates,
    type Money,
} from '@pos/core';
import { t, type MessageKey } from '../i18n';
import type { Rights } from '../till/rights';
import type { CashEventKind, CountLineRow } from './sql';

/**
 * SHF-01 to SHF-10, ADR 0034, ADR 0025 slice 17: the till's shift rules.
 * The money arithmetic is @pos/core's (cash-up.json); this is what the
 * till decides around it. Pure, so tested on Node (tests/shift.test.ts).
 */

/**
 * The notes and coins counted when a business has not chosen its own,
 * largest first, and the difference that needs approval: about one US
 * dollar. Mirrors App\Domain\Shifts\CashDefaults.
 */
const DEFAULT_DENOMINATIONS: Record<string, number[]> = {
    USD: [10000, 5000, 2000, 1000, 500, 200, 100],
    ZWG: [20000, 10000, 5000, 2000, 1000, 500, 200, 100],
    ZAR: [20000, 10000, 5000, 2000, 1000, 500, 200, 100],
};

const DEFAULT_THRESHOLDS: Record<string, number> = {
    USD: 100,
    ZWG: 2500,
    ZAR: 2000,
};

/** A shift open longer than this is pointed out on the till. */
const STALE_MS = 24 * 60 * 60 * 1000;

export type CurrencyRow = {
    currency: string;
    smallest_cash_minor: number | null;
    cash_denominations: string | null;
    variance_threshold_minor: number | null;
    archived_at: string | null;
    position: number | null;
};

export type CashCurrency = {
    code: string;
    /** Minor units, largest first. */
    denominations: number[];
    /** Minor units: a difference above it needs approval. */
    threshold: number;
};

/**
 * SHF-04: the currencies counted at a cash-up: those enabled and taken in
 * cash, in the business's order, each with its notes and coins (never one
 * smaller than the smallest cash) and its threshold.
 */
export function cashCurrencies(rows: readonly CurrencyRow[]): CashCurrency[] {
    return [...rows]
        .filter(
            (row) =>
                row.archived_at === null && row.smallest_cash_minor !== null,
        )
        .sort((a, b) => (a.position ?? 0) - (b.position ?? 0))
        .map((row) => {
            const smallest = row.smallest_cash_minor ?? 1;
            const chosen =
                parseDenominations(row.cash_denominations) ??
                DEFAULT_DENOMINATIONS[row.currency] ??
                [];

            return {
                code: row.currency,
                denominations: chosen
                    .filter((minor) => minor >= smallest)
                    .sort((a, b) => b - a),
                threshold:
                    row.variance_threshold_minor ??
                    DEFAULT_THRESHOLDS[row.currency] ??
                    0,
            };
        });
}

function parseDenominations(json: string | null): number[] | null {
    if (json === null) {
        return null;
    }

    try {
        const value: unknown = JSON.parse(json);

        return Array.isArray(value) &&
            value.every((v) => Number.isSafeInteger(v) && (v as number) > 0)
            ? (value as number[])
            : null;
    } catch {
        return null;
    }
}

const WHOLE = /^\d{1,7}$/;

/**
 * SHF-05: what was typed on the count screen as count lines, by currency
 * and denomination as shown. Blanks are not counted; anything but a whole
 * number of notes is refused.
 */
export function countLines(
    entries: readonly {
        code: string;
        quantities: Readonly<Record<number, string>>;
    }[],
): CountLineRow[] {
    return entries.flatMap(({ code, quantities }) =>
        Object.entries(quantities)
            .sort(([a], [b]) => Number(b) - Number(a))
            .flatMap(([denomination, typed]) => {
                const text = typed.trim();

                if (text === '') {
                    return [];
                }

                if (!WHOLE.test(text)) {
                    throw new MoneyRuleViolation(
                        'A count is a whole number of notes or coins.',
                    );
                }

                return [
                    {
                        currency: code,
                        denomination_minor: Number(denomination),
                        quantity: Number(text),
                    },
                ];
            }),
    );
}

const lineMoney = (lines: readonly CountLineRow[]) =>
    lines.map((line) => ({
        denomination: money(line.currency, line.denomination_minor),
        quantity: line.quantity,
    }));

/** SHF-01: the opening float per currency. */
export function floatOf(lines: readonly CountLineRow[]): Money[] {
    return cashCounted(lineMoney(lines));
}

/** SHF-05: what a count came to per currency. */
export function countedOf(lines: readonly CountLineRow[]): Money[] {
    return cashCounted(lineMoney(lines));
}

/** SHF-04: the float plus every signed cash movement of the shift. */
export function expectedOf(
    float: readonly CountLineRow[],
    movements: readonly { currency: string; amount_minor: number }[],
): Money[] {
    return cashExpected(
        floatOf(float),
        movements.map((m) => money(m.currency, m.amount_minor)),
    );
}

/** The till's expected cash as the server reads it: minor units by currency. */
export function expectedForUpload(
    expected: readonly Money[],
): Record<string, number> {
    return Object.fromEntries(expected.map((m) => [m.currency, m.minor]));
}

/**
 * SHF-06, SHF-07: the difference per currency, and the currencies over
 * their threshold. A currency with no threshold on this till (a change
 * given in a currency not taken as cash) counts as over when it differs.
 */
export function closeCheck(
    counted: readonly Money[],
    expected: readonly Money[],
    thresholds: ReadonlyMap<string, number>,
): { variances: Money[]; over: string[] } {
    const variances = cashVariance(counted, expected);

    return {
        variances,
        over: variances
            .filter((variance) =>
                overThreshold(
                    variance,
                    money(
                        variance.currency,
                        thresholds.get(variance.currency) ?? 0,
                    ),
                ),
            )
            .map((variance) => variance.currency),
    };
}

const REASONS = [
    'petty_cash',
    'owner_withdrawal',
    'bank_deposit',
    'float_top_up',
    'other',
] as const;

/** SHF-03, ADR 0035: pay-outs only. Stock bought is not an expense. */
const SPENDING = ['expense', 'stock_purchase'] as const;

export type CashReason = (typeof REASONS)[number] | (typeof SPENDING)[number];

/** EXP-01: what an expense can be for. Mirrors App\Domain\Expenses\ExpenseCategory. */
export const EXPENSE_CATEGORIES = [
    'rent',
    'electricity',
    'transport',
    'wages',
    'airtime',
    'stock_related',
    'other',
] as const;

export type ExpenseCategory = (typeof EXPENSE_CATEGORIES)[number];

/**
 * SHF-02, SHF-03: the reasons offered for a cash event; none for a drop or
 * a no-sale. `expenses` is the TillExpenses flag (ADR 0035).
 */
export function cashReasons(
    kind: CashEventKind,
    expenses: boolean,
): CashReason[] {
    if (kind === 'pay_out' && expenses) {
        return [...SPENDING, ...REASONS];
    }

    return kind === 'pay_in' || kind === 'pay_out' ? [...REASONS] : [];
}

/** What a cash event saves besides who, when and which shift. */
export type CashEntry = {
    currency: string | null;
    amountMinor: number | null;
    reason: CashReason | null;
    note: string | null;
    expenseCategory: ExpenseCategory | null;
    /** The exchange rate in force, kept with an expense (ADR 0002). */
    rate: string | null;
};

/**
 * SHF-02 to SHF-04, ADR 0035: what was typed as the row to save, or the
 * message that says what is missing. Only an expense carries a category and
 * the rate in force. With no rate on this till it is still saved: the
 * server uses its own rate and flags it (ADR 0006).
 */
export function cashEntry(
    kind: CashEventKind,
    typed: {
        amount: Money | null;
        reason: CashReason;
        category: ExpenseCategory | null;
        note: string;
    },
    rates: ExchangeRates,
): CashEntry | MessageKey {
    const moves = kind !== 'no_sale';
    const amount = moves ? typed.amount : null;

    if (moves && (amount === null || amount.minor <= 0)) {
        return 'shift.cash.amount.invalid';
    }

    const reason =
        kind === 'pay_in' || kind === 'pay_out' ? typed.reason : null;
    const isExpense = kind === 'pay_out' && reason === 'expense';
    const category = isExpense ? typed.category : null;
    const note = typed.note.trim().slice(0, 255);

    if (isExpense && category === null) {
        return 'shift.cash.category.required';
    }

    if (note === '' && (reason === 'other' || category === 'other')) {
        return 'shift.cash.note.required';
    }

    return {
        currency: amount?.currency ?? null,
        amountMinor: amount?.minor ?? null,
        reason,
        note: note === '' ? null : note,
        expenseCategory: category,
        rate:
            isExpense && amount !== null && rates.supports(amount.currency)
                ? rates.rateText(amount.currency)
                : null,
    };
}

/** SHF-01: opening, counting and closing a shift. */
export function mayRunShift(rights: Rights): boolean {
    return rights.permissions.has('shifts.run');
}

/**
 * SHF-02, SHF-10: cash in and out of the drawer. Mirrors
 * App\Domain\Shifts\CashEventKind::permission(), which the server checks.
 */
export function mayCashEvent(rights: Rights, kind: CashEventKind): boolean {
    const needed = {
        pay_in: 'cash.pay_in_out',
        pay_out: 'cash.pay_in_out',
        drop: 'shifts.run',
        no_sale: 'drawer.no_sale',
    }[kind];

    return rights.permissions.has(needed);
}

/** May approve a cash event for someone without the right, with their PIN. */
export function mayApproveCashEvent(
    rights: Rights,
    kind: CashEventKind,
): boolean {
    return (
        rights.permissions.has('approvals.give') && mayCashEvent(rights, kind)
    );
}

/** SHF-05: counts are blind; only these people see the expected cash at the till. */
export function seesExpectedCash(rights: Rights): boolean {
    return rights.permissions.has('shifts.see_expected');
}

/** SHF-07: who may approve a difference over the threshold. */
export function mayApproveVariance(rights: Rights): boolean {
    return rights.permissions.has('approvals.give');
}

/** A shift open for more than a day: most often one never closed. */
export function isStale(openedAt: string, now: Date): boolean {
    return now.getTime() - new Date(openedAt).getTime() > STALE_MS;
}

/**
 * RET-06, ADR 0034: with shifts, a sale may be voided only in the shift it
 * was made in, while that shift is open. Undefined for a sale made before
 * shifts, which keeps the same-day rule.
 */
export function voidBlockByShift(
    saleShiftId: string | null,
    openShiftId: string | null,
): 'other_shift' | null | undefined {
    if (saleShiftId === null) {
        return undefined;
    }

    return saleShiftId === openShiftId ? null : 'other_shift';
}

/**
 * SHF-08: the shift summed up for WhatsApp. The till opens WhatsApp with
 * no number; the cashier chooses whom to send it to.
 */
export function shiftMessage(summary: {
    till: string;
    openedAt: string;
    closedAt: string;
    rows: readonly { expected: Money; counted: Money; variance: Money }[];
}): string {
    return [
        t('shift.message.title', { till: summary.till }),
        t('shift.message.times', {
            opened: summary.openedAt,
            closed: summary.closedAt,
        }),
        ...summary.rows.map((row) =>
            t('shift.message.row', {
                expected: format(row.expected),
                counted: format(row.counted),
                variance: format(row.variance),
            }),
        ),
    ].join('\n');
}
