import { DatabaseSync } from 'node:sqlite';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { accountPaymentInsert } from '../src/credit/payment';
import { voidInsert } from '../src/refund/rows';
import { saleInsert, type SaleRowValues } from '../src/sale-rows';
import {
    cashEventWrites,
    countWrites,
    FLOAT_LINES,
    OPEN_SHIFT,
    openShiftWrites,
    SHIFT_MOVEMENTS,
    shiftMovementParams,
    type Statement,
} from '../src/shifts/sql';

/**
 * The till's shift queries and writes run on SQLite (SHF-01 to SHF-05,
 * ADR 0034, ADR 0025 slice 17): the open shift, its float, the cash
 * movements the expected cash is worked out from, and every row it writes.
 * A sale, refund or void takes the till's open shift in the same insert.
 */
let db: DatabaseSync;

const device = { business_id: 'b', store_id: 's', id: 'd' };

function run(statements: Statement[]): void {
    for (const { sql, params } of statements) {
        db.prepare(sql).run(...params);
    }
}

function rows<T>(sql: string, params: (string | number | null)[]): T[] {
    return db.prepare(sql).all(...params) as T[];
}

beforeEach(() => {
    db = new DatabaseSync(':memory:');
    db.exec(`
        CREATE TABLE shifts (id TEXT PRIMARY KEY, business_id TEXT, store_id TEXT, device_id TEXT,
            opened_by_membership_id TEXT, device_created_at TEXT);
        CREATE TABLE shift_counts (id TEXT PRIMARY KEY, business_id TEXT, shift_id TEXT, kind TEXT,
            store_id TEXT, device_id TEXT, membership_id TEXT, approved_by_membership_id TEXT,
            reason TEXT, expected TEXT, device_created_at TEXT);
        CREATE TABLE shift_count_lines (id TEXT PRIMARY KEY, business_id TEXT, count_id TEXT,
            position INTEGER, currency TEXT, denomination_minor INTEGER, quantity INTEGER, loose INTEGER);
        CREATE TABLE cash_events (id TEXT PRIMARY KEY, business_id TEXT, store_id TEXT, device_id TEXT,
            shift_id TEXT, kind TEXT, currency TEXT, amount_minor INTEGER, reason TEXT, note TEXT,
            membership_id TEXT, approved_by_membership_id TEXT, device_created_at TEXT,
            expense_category TEXT, rate TEXT);
        CREATE TABLE sales (id TEXT PRIMARY KEY, business_id TEXT, store_id TEXT, device_id TEXT,
            cashier_membership_id TEXT, receipt_number TEXT, currency TEXT, base_currency TEXT, rate TEXT,
            prices_include_tax INTEGER, subtotal_minor INTEGER, discount_minor INTEGER,
            cart_discount_minor INTEGER, tax_minor INTEGER, total_minor INTEGER, rounding_minor INTEGER,
            device_created_at TEXT, price_level_id TEXT, price_level_approved_by_membership_id TEXT,
            cart_discount_approved_by_membership_id TEXT, customer_id TEXT,
            credit_approved_by_membership_id TEXT, shift_id TEXT);
        CREATE TABLE sale_tenders (id TEXT PRIMARY KEY, sale_id TEXT, kind TEXT, currency TEXT, amount_minor INTEGER);
        CREATE TABLE sale_change_parts (id TEXT PRIMARY KEY, sale_id TEXT, kind TEXT, currency TEXT, amount_minor INTEGER);
        CREATE TABLE refunds (id TEXT PRIMARY KEY, shift_id TEXT);
        CREATE TABLE refund_payouts (id TEXT PRIMARY KEY, refund_id TEXT, kind TEXT, currency TEXT, amount_minor INTEGER);
        CREATE TABLE sale_voids (id TEXT PRIMARY KEY, business_id TEXT, store_id TEXT, device_id TEXT,
            sale_id TEXT, cashier_membership_id TEXT, approved_by_membership_id TEXT, reason TEXT,
            device_created_at TEXT, shift_id TEXT);
        CREATE TABLE account_payments (id TEXT PRIMARY KEY, business_id TEXT, store_id TEXT, device_id TEXT,
            shift_id TEXT, customer_id TEXT, membership_id TEXT, payment_method_id TEXT, method TEXT,
            currency TEXT, amount_minor INTEGER, rate TEXT, account_currency TEXT, account_minor INTEGER,
            account_rate TEXT, reference TEXT, occurred_at TEXT, created_at TEXT);
    `);
});

function open(id: string, at: string, deviceId = 'd'): void {
    run(
        openShiftWrites(
            { ...device, id: deviceId },
            {
                shiftId: id,
                countId: `${id}-open`,
                membershipId: 'm',
                at,
                lines: [
                    { currency: 'USD', denomination_minor: 1000, quantity: 2 },
                    { currency: 'ZAR', denomination_minor: 5000, quantity: 1 },
                ],
                lineIds: [`${id}-l1`, `${id}-l2`],
            },
        ),
    );
}

function close(
    shiftId: string,
    kind: 'close' | 'office_close' = 'close',
): void {
    db.prepare(
        "INSERT INTO shift_counts (id, shift_id, kind, device_id, device_created_at) VALUES (?, ?, ?, 'd', '2026-11-27T18:00:00Z')",
    ).run(`${shiftId}-${kind}`, shiftId, kind);
}

const sale = (id: string): SaleRowValues => ({
    id,
    businessId: 'b',
    storeId: 's',
    deviceId: 'd',
    cashierMembershipId: 'm',
    receiptNumber: `R-${id}`,
    currency: 'USD',
    baseCurrency: 'USD',
    rate: '1',
    pricesIncludeTax: true,
    subtotalMinor: 950,
    discountMinor: 0,
    cartDiscountMinor: 0,
    taxMinor: 0,
    totalMinor: 950,
    roundingMinor: 0,
    at: '2026-11-27T10:00:00Z',
    priceLevelId: null,
    priceLevelApprovedBy: null,
    cartDiscountApprovedBy: null,
    customerId: null,
    creditApprovedBy: null,
});

describe('OPEN_SHIFT', () => {
    it("is this till's newest shift with no close", () => {
        open('a', '2026-11-26T08:00:00Z');
        close('a');
        open('b', '2026-11-27T08:00:00Z');
        open('other', '2026-11-27T09:00:00Z', 'd2');

        expect(rows<{ id: string }>(OPEN_SHIFT, ['d'])).toEqual([
            {
                id: 'b',
                device_created_at: '2026-11-27T08:00:00Z',
                opened_by_membership_id: 'm',
            },
        ]);
    });

    it('is none once the office closed it', () => {
        open('a', '2026-11-27T08:00:00Z');
        close('a', 'office_close');

        expect(rows(OPEN_SHIFT, ['d'])).toEqual([]);
    });
});

describe('the float and the movements', () => {
    it('reads the opening count', () => {
        open('a', '2026-11-27T08:00:00Z');

        expect(rows(FLOAT_LINES, ['a'])).toEqual([
            { currency: 'USD', denomination_minor: 1000, quantity: 2 },
            { currency: 'ZAR', denomination_minor: 5000, quantity: 1 },
        ]);
    });

    it('nets cash tenders, change, refunds, voids and cash events in the shift', () => {
        open('a', '2026-11-27T08:00:00Z');
        run([saleInsert(sale('s1'))]);
        db.exec(`
            INSERT INTO sale_tenders VALUES ('t1', 's1', 'cash', 'USD', 1000), ('t2', 's1', 'electronic', 'USD', 500);
            INSERT INTO sale_change_parts VALUES ('c1', 's1', 'cash', 'ZWG', 2000);
            INSERT INTO refunds VALUES ('r1', 'a'), ('r-old', NULL);
            INSERT INTO refund_payouts VALUES ('p1', 'r1', 'cash', 'USD', 300), ('p2', 'r1', 'wallet', 'USD', 100),
                ('p3', 'r-old', 'cash', 'USD', 999);
        `);
        run([
            voidInsert(device, {
                voidId: 'v1',
                saleId: 's1',
                cashierMembershipId: 'm',
                approvedBy: 'boss',
                reason: null,
                at: '2026-11-27T11:00:00Z',
            }),
        ]);
        run(
            cashEventWrites(device, {
                id: 'e1',
                shiftId: 'a',
                kind: 'pay_in',
                currency: 'USD',
                amountMinor: 1000,
                reason: 'float_top_up',
                note: null,
                membershipId: 'm',
                approvedBy: null,
                at: '2026-11-27T12:00:00Z',
            }),
        );
        run(
            cashEventWrites(device, {
                id: 'e2',
                shiftId: 'a',
                kind: 'drop',
                currency: 'USD',
                amountMinor: 500,
                reason: null,
                note: null,
                membershipId: 'm',
                approvedBy: null,
                at: '2026-11-27T12:30:00Z',
            }),
        );
        run(
            cashEventWrites(device, {
                id: 'e3',
                shiftId: 'a',
                kind: 'no_sale',
                currency: null,
                amountMinor: null,
                reason: null,
                note: null,
                membershipId: 'm',
                approvedBy: null,
                at: '2026-11-27T13:00:00Z',
            }),
        );

        const moved = rows<{ currency: string; amount_minor: number }>(
            SHIFT_MOVEMENTS,
            shiftMovementParams('a'),
        );
        const totals = new Map<string, number>();

        for (const row of moved) {
            totals.set(
                row.currency,
                (totals.get(row.currency) ?? 0) + row.amount_minor,
            );
        }

        // USD: +10 sale, -3 refund, -10 void, +10 pay-in, -5 drop = 2.
        // ZWG: -20 change, +20 void = 0.
        expect(Object.fromEntries(totals)).toEqual({ USD: 200, ZWG: 0 });
    });
});

describe('an expense paid from the till (SHF-03, ADR 0035)', () => {
    const event = {
        shiftId: 'a',
        currency: 'ZWG',
        amountMinor: 5000,
        note: null,
        membershipId: 'm',
        approvedBy: null,
        at: '2026-11-27T12:00:00Z',
    };

    it('is one pay-out with its category and rate, and takes the cash out once', () => {
        open('a', '2026-11-27T08:00:00Z');
        run(
            cashEventWrites(device, {
                ...event,
                id: 'e1',
                kind: 'pay_out',
                reason: 'expense',
                expenseCategory: 'transport',
                rate: '25',
            }),
        );

        expect(
            rows(
                'SELECT id, kind, reason, expense_category, rate FROM cash_events',
                [],
            ),
        ).toEqual([
            {
                id: 'e1',
                kind: 'pay_out',
                reason: 'expense',
                expense_category: 'transport',
                rate: '25',
            },
        ]);
        expect(rows(SHIFT_MOVEMENTS, shiftMovementParams('a'))).toEqual([
            { currency: 'ZWG', amount_minor: -5000 },
        ]);
    });

    it('leaves the category and rate empty on any other cash event', () => {
        run(
            cashEventWrites(device, {
                ...event,
                id: 'e2',
                kind: 'pay_out',
                reason: 'petty_cash',
            }),
        );

        expect(
            rows('SELECT expense_category, rate FROM cash_events', []),
        ).toEqual([{ expense_category: null, rate: null }]);
    });
});

describe('writes take the open shift', () => {
    it("puts a sale and a void in the till's open shift, and none without one", () => {
        run([saleInsert(sale('before'))]);
        open('a', '2026-11-27T08:00:00Z');
        run([saleInsert(sale('in'))]);
        run([
            voidInsert(device, {
                voidId: 'v1',
                saleId: 'in',
                cashierMembershipId: 'm',
                approvedBy: 'boss',
                reason: 'Wrong item',
                at: '2026-11-27T11:00:00Z',
            }),
        ]);

        expect(rows('SELECT id, shift_id FROM sales ORDER BY id', [])).toEqual([
            { id: 'before', shift_id: null },
            { id: 'in', shift_id: 'a' },
        ]);
        expect(rows('SELECT shift_id FROM sale_voids', [])).toEqual([
            { shift_id: 'a' },
        ]);
    });

    it('writes a closing count with its lines, the expected cash and the approval', () => {
        open('a', '2026-11-27T08:00:00Z');
        run(
            countWrites(device, {
                countId: 'c1',
                shiftId: 'a',
                kind: 'close',
                membershipId: 'm',
                approvedBy: 'boss',
                reason: 'Gave too much change',
                expected: { USD: 3200 },
                at: '2026-11-27T18:00:00Z',
                lines: [
                    { currency: 'USD', denomination_minor: 1000, quantity: 3 },
                ],
                lineIds: ['c1-l1'],
            }),
        );

        expect(
            rows(
                "SELECT kind, store_id, device_id, approved_by_membership_id, reason, expected FROM shift_counts WHERE id = 'c1'",
                [],
            ),
        ).toEqual([
            {
                kind: 'close',
                store_id: 's',
                device_id: 'd',
                approved_by_membership_id: 'boss',
                reason: 'Gave too much change',
                expected: '{"USD":3200}',
            },
        ]);
        expect(
            rows(
                "SELECT position, currency, denomination_minor, quantity, loose FROM shift_count_lines WHERE count_id = 'c1'",
                [],
            ),
        ).toEqual([
            {
                position: 1,
                currency: 'USD',
                denomination_minor: 1000,
                quantity: 3,
                loose: 0,
            },
        ]);
        expect(rows(OPEN_SHIFT, ['d'])).toEqual([]);
    });

    it("puts a payment on account in the till's open shift, and its cash in the drawer (CRD-03)", () => {
        open('a', '2026-11-27T08:00:00Z');
        const pay = (
            id: string,
            method: string,
            paymentMethodId: string | null,
        ) =>
            accountPaymentInsert(device, {
                id,
                customerId: 'c1',
                membershipId: 'm',
                paymentMethodId,
                method,
                currency: 'ZWG',
                amountMinor: 40000,
                rate: '40',
                accountCurrency: 'USD',
                accountMinor: 1000,
                accountRate: '1',
                reference: null,
                at: '2026-11-27T12:00:00Z',
            });
        run([pay('p1', 'cash', null), pay('p2', 'ecocash', 'pm-eco')]);

        const stored = rows<Record<string, unknown>>(
            'SELECT * FROM account_payments ORDER BY id',
            [],
        );

        expect(stored[0]).toMatchObject({
            business_id: 'b',
            store_id: 's',
            device_id: 'd',
            shift_id: 'a',
            customer_id: 'c1',
            method: 'cash',
            currency: 'ZWG',
            amount_minor: 40000,
            rate: '40',
            account_currency: 'USD',
            account_minor: 1000,
            account_rate: '1',
            occurred_at: '2026-11-27T12:00:00Z',
            created_at: null,
        });
        expect(
            rows(SHIFT_MOVEMENTS, shiftMovementParams('a')).filter(
                (r) => (r as { currency: string }).currency === 'ZWG',
            ),
        ).toEqual([{ currency: 'ZWG', amount_minor: 40000 }]);
    });
});
