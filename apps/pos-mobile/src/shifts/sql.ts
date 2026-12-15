/**
 * SHF-01 to SHF-05, ADR 0034: the till's shift queries and writes, as SQL
 * and parameters so they run on SQLite in tests (tests/shift-sql.test.ts).
 * Every row is append-only: a shift is closed by a closing count, never by
 * changing the shift.
 */
export type Statement = { sql: string; params: (string | number | null)[] };

export type CountLineRow = {
    currency: string;
    denomination_minor: number;
    quantity: number;
};

export type CountKind = 'open' | 'mid' | 'close';

export type CashEventKind = 'pay_in' | 'pay_out' | 'drop' | 'no_sale';

type Device = { business_id: string; store_id: string; id: string };

/** No closing count, from the till or the office. */
const STILL_OPEN = `NOT EXISTS (SELECT 1 FROM shift_counts c WHERE c.shift_id = s.id AND c.kind IN ('close', 'office_close'))`;

/**
 * The till's open shift: its newest shift with no closing count. Param:
 * the device id.
 */
export const OPEN_SHIFT = `SELECT s.id, s.device_created_at, s.opened_by_membership_id
    FROM shifts s WHERE s.device_id = ? AND ${STILL_OPEN}
    ORDER BY s.device_created_at DESC, s.id DESC LIMIT 1`;

/**
 * The open shift's id inside an insert, so a sale, refund or void takes
 * the shift it was made in without asking first. One param: the device id.
 */
export const OPEN_SHIFT_ID = `(SELECT s.id FROM shifts s WHERE s.device_id = ? AND ${STILL_OPEN}
    ORDER BY s.device_created_at DESC, s.id DESC LIMIT 1)`;

/** The opening float's lines. Param: the shift id. */
export const FLOAT_LINES = `SELECT l.currency, l.denomination_minor, l.quantity
    FROM shift_count_lines l JOIN shift_counts c ON c.id = l.count_id
    WHERE c.shift_id = ? AND c.kind = 'open'
    ORDER BY l.position`;

/**
 * Every cash movement in the shift, signed (in is positive), mirroring the
 * server's cash_movements (App\Domain\Sales\Actions\RecordMovements and
 * RecordShiftActivity): cash tenders in, cash change out, cash refunds
 * out, a void's cash reversed, pay-ins in, pay-outs and drops out, and
 * cash paid on account in (CRD-03, RecordTillAccountPayment). Params:
 * shiftMovementParams().
 */
export const SHIFT_MOVEMENTS = `
    SELECT t.currency, t.amount_minor FROM sale_tenders t JOIN sales s ON s.id = t.sale_id
        WHERE s.shift_id = ? AND t.kind = 'cash'
    UNION ALL
    SELECT p.currency, -p.amount_minor FROM sale_change_parts p JOIN sales s ON s.id = p.sale_id
        WHERE s.shift_id = ? AND p.kind = 'cash'
    UNION ALL
    SELECT p.currency, -p.amount_minor FROM refund_payouts p JOIN refunds r ON r.id = p.refund_id
        WHERE r.shift_id = ? AND p.kind = 'cash'
    UNION ALL
    SELECT t.currency, -t.amount_minor FROM sale_tenders t JOIN sale_voids v ON v.sale_id = t.sale_id
        WHERE v.shift_id = ? AND t.kind = 'cash'
    UNION ALL
    SELECT p.currency, p.amount_minor FROM sale_change_parts p JOIN sale_voids v ON v.sale_id = p.sale_id
        WHERE v.shift_id = ? AND p.kind = 'cash'
    UNION ALL
    SELECT e.currency, CASE e.kind WHEN 'pay_in' THEN e.amount_minor ELSE -e.amount_minor END
        FROM cash_events e WHERE e.shift_id = ? AND e.kind IN ('pay_in', 'pay_out', 'drop')
    UNION ALL
    SELECT a.currency, a.amount_minor FROM account_payments a
        WHERE a.shift_id = ? AND a.method = 'cash'`;

export function shiftMovementParams(shiftId: string): string[] {
    return Array.from({ length: 7 }, () => shiftId);
}

/** SHF-01: the shift and its opening count, in one transaction. */
export function openShiftWrites(
    device: Device,
    open: {
        shiftId: string;
        countId: string;
        membershipId: string;
        at: string;
        lines: readonly CountLineRow[];
        lineIds: readonly string[];
    },
): Statement[] {
    return [
        {
            sql: `INSERT INTO shifts (id, business_id, store_id, device_id, opened_by_membership_id, device_created_at)
                VALUES (?, ?, ?, ?, ?, ?)`,
            params: [
                open.shiftId,
                device.business_id,
                device.store_id,
                device.id,
                open.membershipId,
                open.at,
            ],
        },
        ...countWrites(device, {
            countId: open.countId,
            shiftId: open.shiftId,
            kind: 'open',
            membershipId: open.membershipId,
            approvedBy: null,
            reason: null,
            expected: null,
            at: open.at,
            lines: open.lines,
            lineIds: open.lineIds,
        }),
    ];
}

/**
 * SHF-01, SHF-04, SHF-05: a count and its lines. The expected cash goes up
 * only when the till worked it out, for the server to compare (it never
 * trusts it).
 */
export function countWrites(
    device: Device,
    count: {
        countId: string;
        shiftId: string;
        kind: CountKind;
        membershipId: string;
        approvedBy: string | null;
        reason: string | null;
        expected: Record<string, number> | null;
        at: string;
        lines: readonly CountLineRow[];
        lineIds: readonly string[];
    },
): Statement[] {
    return [
        {
            sql: `INSERT INTO shift_counts (id, business_id, shift_id, kind, store_id, device_id, membership_id,
                    approved_by_membership_id, reason, expected, device_created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            params: [
                count.countId,
                device.business_id,
                count.shiftId,
                count.kind,
                device.store_id,
                device.id,
                count.membershipId,
                count.approvedBy,
                count.reason,
                count.expected === null ? null : JSON.stringify(count.expected),
                count.at,
            ],
        },
        ...count.lines.map((line, i) => ({
            sql: `INSERT INTO shift_count_lines (id, business_id, count_id, position, currency,
                    denomination_minor, quantity, loose)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0)`,
            params: [
                count.lineIds[i] ?? '',
                device.business_id,
                count.countId,
                i + 1,
                line.currency,
                line.denomination_minor,
                line.quantity,
            ],
        })),
    ];
}

/** SHF-02, SHF-04, SHF-10: a pay-in, pay-out, drop or no-sale. */
export function cashEventWrites(
    device: Device,
    event: {
        id: string;
        shiftId: string | null;
        kind: CashEventKind;
        currency: string | null;
        amountMinor: number | null;
        reason: string | null;
        note: string | null;
        membershipId: string;
        approvedBy: string | null;
        at: string;
        /** SHF-03, ADR 0035: only for a pay-out that is an expense. */
        expenseCategory?: string | null;
        rate?: string | null;
    },
): Statement[] {
    return [
        {
            sql: `INSERT INTO cash_events (id, business_id, store_id, device_id, shift_id, kind, currency,
                    amount_minor, reason, note, membership_id, approved_by_membership_id, device_created_at,
                    expense_category, rate)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            params: [
                event.id,
                device.business_id,
                device.store_id,
                device.id,
                event.shiftId,
                event.kind,
                event.currency,
                event.amountMinor,
                event.reason,
                event.note,
                event.membershipId,
                event.approvedBy,
                event.at,
                event.expenseCategory ?? null,
                event.rate ?? null,
            ],
        },
    ];
}
