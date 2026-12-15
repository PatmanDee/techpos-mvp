import { DatabaseSync } from 'node:sqlite';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    ACCOUNT_PENDING,
    accountPendingParams,
    type AccountPendingRow,
} from '../src/credit/credit';

/**
 * ACCOUNT_PENDING run on SQLite (CRD-01, CRD-03, ADR 0033 part 11): only
 * this till's rows the server has not stored yet count, for the customer
 * or the one they were merged into, and a refund's own customer wins over
 * the sale's. The tables hold only the columns the query reads.
 */
let db: DatabaseSync;

beforeEach(() => {
    db = new DatabaseSync(':memory:');
    db.exec(`
        CREATE TABLE sales (id TEXT PRIMARY KEY, customer_id TEXT, server_received_at TEXT);
        CREATE TABLE sale_tenders (id TEXT PRIMARY KEY, sale_id TEXT, kind TEXT, currency TEXT, amount_minor INTEGER);
        CREATE TABLE refunds (id TEXT PRIMARY KEY, sale_id TEXT, customer_id TEXT, server_received_at TEXT);
        CREATE TABLE refund_payouts (id TEXT PRIMARY KEY, refund_id TEXT, kind TEXT, currency TEXT, amount_minor INTEGER);
        CREATE TABLE sale_voids (id TEXT PRIMARY KEY, sale_id TEXT, server_received_at TEXT);
        CREATE TABLE account_payments (id TEXT PRIMARY KEY, customer_id TEXT, currency TEXT, amount_minor INTEGER,
            account_currency TEXT, account_minor INTEGER, created_at TEXT);
    `);
});

function sale(
    id: string,
    customer: string | null,
    received: string | null = null,
): void {
    db.prepare('INSERT INTO sales VALUES (?, ?, ?)').run(
        id,
        customer,
        received,
    );
}

function tender(
    sale: string,
    kind: string,
    amount: number,
    currency = 'USD',
): void {
    db.prepare('INSERT INTO sale_tenders VALUES (?, ?, ?, ?, ?)').run(
        `${sale}-${kind}-${amount}`,
        sale,
        kind,
        currency,
        amount,
    );
}

function refund(
    id: string,
    sale: string,
    customer: string | null,
    payouts: [string, number][],
    received: string | null = null,
): void {
    db.prepare('INSERT INTO refunds VALUES (?, ?, ?, ?)').run(
        id,
        sale,
        customer,
        received,
    );
    for (const [kind, amount] of payouts) {
        db.prepare('INSERT INTO refund_payouts VALUES (?, ?, ?, ?, ?)').run(
            `${id}-${kind}-${amount}`,
            id,
            kind,
            'USD',
            amount,
        );
    }
}

function voided(sale: string, received: string | null = null): void {
    db.prepare('INSERT INTO sale_voids VALUES (?, ?, ?)').run(
        `void-${sale}`,
        sale,
        received,
    );
}

function payment(
    id: string,
    customer: string | null,
    accountMinor: number,
    created: string | null = null,
): void {
    db.prepare('INSERT INTO account_payments VALUES (?, ?, ?, ?, ?, ?, ?)').run(
        id,
        customer,
        'ZWG',
        accountMinor * 40,
        'USD',
        accountMinor,
        created,
    );
}

function pending(customer: string, survivor = customer): AccountPendingRow[] {
    return db
        .prepare(ACCOUNT_PENDING)
        .all(
            ...accountPendingParams(customer, survivor),
        ) as AccountPendingRow[];
}

describe('ACCOUNT_PENDING on SQLite', () => {
    it("counts this till's account tenders the server has not stored", () => {
        sale('s1', 'c1');
        tender('s1', 'account', 3000);
        tender('s1', 'cash', 500);
        sale('s2', 'c1', '2026-12-14T10:00:00Z');
        tender('s2', 'account', 9900);
        sale('s3', 'c2');
        tender('s3', 'account', 100);

        expect(pending('c1')).toEqual([
            { sign: 'charge', currency: 'USD', amount_minor: 3000 },
        ]);
    });

    it('counts the customer they were merged into', () => {
        sale('s1', 'survivor');
        tender('s1', 'account', 1200);

        expect(pending('c1', 'survivor')).toEqual([
            { sign: 'charge', currency: 'USD', amount_minor: 1200 },
        ]);
    });

    it("credits account payouts of waiting refunds, to the refund's customer first", () => {
        sale('s1', 'c1', '2026-12-14T10:00:00Z');
        refund('r1', 's1', null, [
            ['account', 700],
            ['cash', 100],
        ]);
        refund('r2', 's1', 'c2', [['account', 400]]);
        refund('r3', 's1', null, [['account', 50]], '2026-12-14T11:00:00Z');

        expect(pending('c1')).toEqual([
            { sign: 'credit', currency: 'USD', amount_minor: 700 },
        ]);
        expect(pending('c2')).toEqual([
            { sign: 'credit', currency: 'USD', amount_minor: 400 },
        ]);
    });

    it('credits the account tenders of waiting voids', () => {
        sale('s1', 'c1', '2026-12-14T10:00:00Z');
        tender('s1', 'account', 2500);
        voided('s1');
        sale('s2', 'c1', '2026-12-14T10:00:00Z');
        tender('s2', 'account', 800);
        voided('s2', '2026-12-14T11:00:00Z');

        expect(pending('c1')).toEqual([
            { sign: 'credit', currency: 'USD', amount_minor: 2500 },
        ]);
    });

    it('nets a sale and its void both still waiting to zero', () => {
        sale('s1', 'c1');
        tender('s1', 'account', 1500);
        voided('s1');

        const rows = pending('c1');

        expect(rows).toHaveLength(2);
        expect(rows.map((r) => r.sign).sort()).toEqual(['charge', 'credit']);
    });

    it("credits this till's waiting payments, in the account's currency (CRD-03, ADR 0034)", () => {
        payment('p1', 'c1', 600);
        payment('p2', 'survivor', 150);
        payment('p3', null, 900, '2026-12-14T10:00:00Z');
        payment('p4', 'c2', 50);

        expect(pending('c1', 'survivor')).toEqual([
            { sign: 'credit', currency: 'USD', amount_minor: 600 },
            { sign: 'credit', currency: 'USD', amount_minor: 150 },
        ]);
    });
});
