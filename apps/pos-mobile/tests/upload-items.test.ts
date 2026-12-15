import { describe, expect, it } from 'vite-plus/test';
import {
    flaggedAdjustments,
    flaggedSales,
    flaggedTicketVersions,
    toUploadItems,
    type QueuedWrite,
} from '../src/sync/upload-items';

/*
| ADR 0012: one PowerSync transaction becomes one upload batch, in the shape
| apps/platform/tests/Feature/Sync/SyncUploadTest.php accepts.
*/

function write(
    table: string,
    opData: Record<string, unknown>,
    clientId: number,
): QueuedWrite {
    return {
        op: 'PUT' as QueuedWrite['op'],
        table,
        id: `${table}-id`,
        opData,
        clientId,
    };
}

describe('toUploadItems', () => {
    it("sends a quick-added customer and their consents with the customer's own time, consent as true or false (ADR 0031)", () => {
        const items = toUploadItems([
            write(
                'customers',
                {
                    name: 'Rudo Chikwanha',
                    phone: '+263771234567',
                    device_created_at: '2026-12-14T09:00:00.000Z',
                },
                1,
            ),
            write('customer_consents', { purpose: 'details', granted: 1 }, 2),
            write('customer_consents', { purpose: 'messages', granted: 0 }, 3),
        ]);

        expect(items.map((i) => i.device_ts)).toEqual([
            '2026-12-14T09:00:00.000Z',
            '2026-12-14T09:00:00.000Z',
            '2026-12-14T09:00:00.000Z',
        ]);
        expect(items.slice(1).map((i) => i.data.granted)).toEqual([
            true,
            false,
        ]);
    });

    it("gives every row of a sale the sale's own device time", () => {
        const items = toUploadItems([
            write(
                'sales',
                {
                    device_created_at: '2026-11-27T08:15:00.000Z',
                    total_minor: 950,
                },
                1,
            ),
            write('sale_lines', { total_minor: 950 }, 2),
        ]);

        expect(items.map((i) => i.device_ts)).toEqual([
            '2026-11-27T08:15:00.000Z',
            '2026-11-27T08:15:00.000Z',
        ]);
    });

    it('uses a key that is the same on every retry and different for every write', () => {
        const first = toUploadItems([
            write('sales', {}, 7),
            write('sale_lines', {}, 8),
        ]);
        const retried = toUploadItems([
            write('sales', {}, 7),
            write('sale_lines', {}, 8),
        ]);

        expect(retried.map((i) => i.idempotency_key)).toEqual(
            first.map((i) => i.idempotency_key),
        );
        expect(new Set(first.map((i) => i.idempotency_key)).size).toBe(2);
    });

    it('sends booleans as JSON true or false, as the API requires', () => {
        const [sale] = toUploadItems([
            write('sales', { prices_include_tax: 1 }, 1),
        ]);
        const [other] = toUploadItems([
            write('sales', { prices_include_tax: 0 }, 2),
        ]);

        expect(sale?.data.prices_include_tax).toBe(true);
        expect(other?.data.prices_include_tax).toBe(false);
    });

    it("sends a line's tax override as true, false or null (a surcharge line, ADR 0009)", () => {
        const items = toUploadItems([
            write('sale_lines', { price_includes_tax: 1 }, 1),
            write('sale_lines', { price_includes_tax: 0 }, 2),
            write('sale_lines', { price_includes_tax: null }, 3),
            write('sale_lines', { name: 'Bread' }, 4),
        ]);

        expect(items.map((i) => i.data.price_includes_tax)).toEqual([
            true,
            false,
            null,
            undefined,
        ]);
    });

    it('keeps money as integers and decimals as text', () => {
        const [tender] = toUploadItems([
            write(
                'sale_tenders',
                { amount_minor: 4000, rate: '20', currency: 'ZAR' },
                1,
            ),
        ]);

        expect(tender?.data).toEqual({
            amount_minor: 4000,
            rate: '20',
            currency: 'ZAR',
        });
    });

    it('sends a device time the server accepts', () => {
        const [item] = toUploadItems([write('sale_lines', {}, 1)]);

        expect(item?.device_ts).toMatch(
            /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/,
        );
    });
});

// ADR 0025 section 5: a flagged sale shows "Needs attention" on the till.
describe('flaggedSales', () => {
    const crud: QueuedWrite[] = [
        {
            op: 'PUT' as QueuedWrite['op'],
            table: 'sales',
            id: 's1',
            opData: {},
            clientId: 1,
        },
        {
            op: 'PUT' as QueuedWrite['op'],
            table: 'sale_lines',
            id: 'l1',
            opData: { sale_id: 's1' },
            clientId: 2,
        },
    ];

    it('finds the sale behind a flag on the sale or one of its rows', () => {
        expect(
            flaggedSales(crud, [
                { id: 's1', reason: 'rate_differs' },
                { id: 'l1', reason: 'total_mismatch' },
            ]),
        ).toEqual([
            { saleId: 's1', reason: 'rate_differs' },
            { saleId: 's1', reason: 'total_mismatch' },
        ]);
    });

    it("puts a flag without an id on the batch's sale", () => {
        expect(flaggedSales(crud, [{ id: null, reason: 'invalid' }])).toEqual([
            { saleId: 's1', reason: 'invalid' },
        ]);
    });

    it('has nothing to flag without a sale', () => {
        expect(flaggedSales([], [{ id: null, reason: 'invalid' }])).toEqual([]);
    });
});

/*
| RET-02, RET-06 (ADR 0026): a refund or a void uploads as its own batch;
| the server's flags belong on the original sale's receipt.
*/
describe('refunds and voids', () => {
    const entry = (
        table: string,
        id: string,
        opData: Record<string, unknown>,
    ): QueuedWrite => ({
        op: 'PUT' as QueuedWrite['op'],
        table,
        id,
        opData,
        clientId: 1,
    });
    const refund = [
        entry('refunds', 'r1', {
            sale_id: 's1',
            device_created_at: '2026-12-10T09:00:00.000Z',
        }),
        entry('refund_lines', 'rl1', { refund_id: 'r1', restock: 1 }),
        entry('refund_lines', 'rl2', { refund_id: 'r1', restock: 0 }),
        entry('refund_payouts', 'rp1', { refund_id: 'r1' }),
    ];

    it('gives every row of a refund or void its own device time', () => {
        expect(toUploadItems(refund).map((i) => i.device_ts)).toEqual(
            Array(4).fill('2026-12-10T09:00:00.000Z'),
        );
        expect(
            toUploadItems([
                entry('sale_voids', 'v1', {
                    sale_id: 's1',
                    device_created_at: '2026-12-10T09:05:00.000Z',
                }),
            ])[0]?.device_ts,
        ).toBe('2026-12-10T09:05:00.000Z');
    });

    it('sends whether a refunded item goes back to stock as true or false', () => {
        expect(
            toUploadItems(refund)
                .slice(1, 3)
                .map((i) => i.data.restock),
        ).toEqual([true, false]);
    });

    it('puts flags on a refund, its rows or a void on the original sale', () => {
        expect(
            flaggedSales(refund, [
                { id: 'r1', reason: 'over_refunded' },
                { id: 'rl2', reason: 'totals_mismatch' },
                { id: 'rp1', reason: 'conversion_mismatch' },
                { id: null, reason: 'original_missing' },
            ]),
        ).toEqual([
            { saleId: 's1', reason: 'over_refunded' },
            { saleId: 's1', reason: 'totals_mismatch' },
            { saleId: 's1', reason: 'conversion_mismatch' },
            { saleId: 's1', reason: 'original_missing' },
        ]);
        expect(
            flaggedSales(
                [entry('sale_voids', 'v1', { sale_id: 's2' })],
                [{ id: 'v1', reason: 'void_outside_window' }],
            ),
        ).toEqual([{ saleId: 's2', reason: 'void_outside_window' }]);
    });
});

/*
| ADR 0027 part 8: a till's stock adjustment uploads with its lines as one
| batch, dated by when it was made. The server's flags on it or its lines
| belong to the adjustment, never to a sale.
*/
describe('stock adjustments', () => {
    const entry = (
        table: string,
        id: string,
        opData: Record<string, unknown>,
    ): QueuedWrite => ({
        op: 'PUT' as QueuedWrite['op'],
        table,
        id,
        opData,
        clientId: 1,
    });
    const adjustment = [
        entry('stock_adjustments', 'a1', {
            reason: 'damaged',
            occurred_at: '2026-12-11T07:30:00.000Z',
        }),
        entry('stock_adjustment_lines', 'al1', {
            adjustment_id: 'a1',
            quantity: '-2',
        }),
    ];

    it('gives the adjustment and its lines the time it was made', () => {
        expect(toUploadItems(adjustment).map((i) => i.device_ts)).toEqual([
            '2026-12-11T07:30:00.000Z',
            '2026-12-11T07:30:00.000Z',
        ]);
    });

    it('sends the signed quantity as text', () => {
        expect(toUploadItems(adjustment)[1]?.data.quantity).toBe('-2');
    });

    it('puts flags on the adjustment, its lines included, and none on a sale', () => {
        const flagged = [
            { id: 'a1', reason: 'approval_missing' },
            { id: 'al1', reason: 'unknown_adjustment' },
        ];

        expect(flaggedAdjustments(adjustment, flagged)).toEqual([
            { adjustmentId: 'a1', reason: 'approval_missing' },
            { adjustmentId: 'a1', reason: 'unknown_adjustment' },
        ]);
        expect(flaggedSales(adjustment, flagged)).toEqual([]);
    });

    it("puts a flag without an id on the batch's adjustment", () => {
        expect(
            flaggedAdjustments(adjustment, [{ id: null, reason: 'invalid' }]),
        ).toEqual([{ adjustmentId: 'a1', reason: 'invalid' }]);
    });
});

/*
| RET-04 (ADR 0026 part 9): an exchange uploads its refund and new sale as
| one batch. A flag on the refund belongs on the original sale's receipt; a
| flag on the new sale stays on the new sale, though its credit names the
| refund.
*/
describe('exchanges', () => {
    const entry = (
        table: string,
        id: string,
        opData: Record<string, unknown>,
    ): QueuedWrite => ({
        op: 'PUT' as QueuedWrite['op'],
        table,
        id,
        opData,
        clientId: 1,
    });
    const crud = [
        entry('refunds', 'r1', {
            sale_id: 'old',
            device_created_at: '2026-12-14T09:00:00.000Z',
        }),
        entry('refund_payouts', 'rp1', {
            refund_id: 'r1',
            kind: 'exchange',
            exchange_sale_id: 'new',
        }),
        entry('sales', 'new', {
            device_created_at: '2026-12-14T09:00:00.000Z',
        }),
        entry('sale_tenders', 't1', {
            sale_id: 'new',
            kind: 'exchange',
            refund_id: 'r1',
        }),
    ];

    it('puts each flag on the right receipt', () => {
        expect(
            flaggedSales(crud, [
                { id: 'r1', reason: 'exchange_mismatch' },
                { id: 'new', reason: 'exchange_mismatch' },
                { id: 't1', reason: 'conversion_mismatch' },
            ]),
        ).toEqual([
            { saleId: 'old', reason: 'exchange_mismatch' },
            { saleId: 'new', reason: 'exchange_mismatch' },
            { saleId: 'new', reason: 'conversion_mismatch' },
        ]);
    });

    it('sends the links as they were written', () => {
        const items = toUploadItems(crud);

        expect(items[1]?.data.exchange_sale_id).toBe('new');
        expect(items[3]?.data.refund_id).toBe('r1');
    });
});

describe('open tickets (ADR 0030)', () => {
    const ticket = (
        id: string,
        opData: Record<string, unknown>,
        clientId: number,
    ): QueuedWrite => ({
        op: 'PUT' as QueuedWrite['op'],
        table: 'open_tickets',
        id,
        opData,
        clientId,
    });
    const version = (
        id: string,
        opData: Record<string, unknown>,
        clientId: number,
    ): QueuedWrite => ({
        op: 'PUT' as QueuedWrite['op'],
        table: 'open_ticket_versions',
        id,
        opData,
        clientId,
    });
    const cart = {
        lines: [],
        cartDiscount: null,
        level: 'retail',
        levelApprovedBy: null,
    };

    it('gives a new ticket and its first version the time it was saved', () => {
        const items = toUploadItems([
            ticket(
                't1',
                { number: 7, device_created_at: '2026-12-14T08:00:00.000Z' },
                1,
            ),
            version(
                'v1',
                {
                    kind: 'save',
                    cart: JSON.stringify(cart),
                    occurred_at: '2026-12-14T08:00:00.000Z',
                },
                2,
            ),
        ]);

        expect(items.map((i) => i.device_ts)).toEqual([
            '2026-12-14T08:00:00.000Z',
            '2026-12-14T08:00:00.000Z',
        ]);
    });

    it('gives a later version its own time', () => {
        const [item] = toUploadItems([
            version(
                'v2',
                { kind: 'open', occurred_at: '2026-12-14T09:30:00.000Z' },
                3,
            ),
        ]);

        expect(item?.device_ts).toBe('2026-12-14T09:30:00.000Z');
    });

    it('sends the cart as JSON, money still in whole minor units', () => {
        const saved = {
            ...cart,
            lines: [
                {
                    name: 'Bread',
                    unitPrice: { currency: 'USD', minor: 475 },
                    quantity: '2',
                },
            ],
        };
        const [item] = toUploadItems([
            version('v1', { kind: 'save', cart: JSON.stringify(saved) }, 1),
        ]);

        expect(item?.data.cart).toEqual(saved);
    });

    it('sends no cart for a version that is not a save', () => {
        const [item] = toUploadItems([
            version('v1', { kind: 'deleted', cart: null }, 1),
        ]);

        expect(item?.data.cart).toBeNull();
    });

    it("puts a flag on a ticket's own version, and a paid version's on its sale", () => {
        const crud = [
            version('v-save', { kind: 'save' }, 1),
            version('v-paid', { kind: 'paid', sale_id: 'sale-1' }, 2),
        ];
        const flagged = [
            { id: 'v-save', reason: 'ticket_two_tills' },
            { id: 'v-paid', reason: 'ticket_closed' },
        ];

        expect(flaggedTicketVersions(crud, flagged)).toEqual([
            { versionId: 'v-save', reason: 'ticket_two_tills' },
        ]);
        expect(flaggedSales(crud, flagged)).toEqual([
            { saleId: 'sale-1', reason: 'ticket_closed' },
        ]);
    });

    it("keeps a merge paid in a sale's transaction on its own ticket, not the sale (TKT-02)", () => {
        const crud = [
            {
                op: 'PUT' as QueuedWrite['op'],
                table: 'sales',
                id: 'sale-1',
                opData: { receipt_number: 'HRE1-POS1-000001' },
                clientId: 1,
            },
            version(
                'v-merged',
                {
                    kind: 'merged',
                    related_ticket_id: 't4',
                    cart: null,
                    occurred_at: '2026-12-14T09:00:00.000Z',
                },
                2,
            ),
            version('v-paid', { kind: 'paid', sale_id: 'sale-1' }, 3),
        ];
        const flagged = [{ id: 'v-merged', reason: 'ticket_merge_stale' }];

        expect(flaggedTicketVersions(crud, flagged)).toEqual([
            { versionId: 'v-merged', reason: 'ticket_merge_stale' },
        ]);
        expect(flaggedSales(crud, flagged)).toEqual([]);

        const [, item] = toUploadItems(crud);

        expect(item?.data).toMatchObject({
            kind: 'merged',
            related_ticket_id: 't4',
            cart: null,
        });
        expect(item?.device_ts).toBe('2026-12-14T09:00:00.000Z');
    });

    it('sends a split version its cart as JSON', () => {
        const [item] = toUploadItems([
            version(
                'v-split',
                {
                    kind: 'split',
                    related_ticket_id: 't4',
                    cart: JSON.stringify(cart),
                },
                1,
            ),
        ]);

        expect(item?.data.cart).toEqual(cart);
    });
});

describe('shifts (ADR 0034)', () => {
    it("sends a count with its lines at the count's own time, the expected cash as JSON and loose as true or false", () => {
        const items = toUploadItems([
            write(
                'shift_counts',
                {
                    shift_id: 'shift-1',
                    kind: 'close',
                    expected: '{"USD":3200}',
                    device_created_at: '2026-12-14T18:00:00.000Z',
                },
                1,
            ),
            write(
                'shift_count_lines',
                { count_id: 'shift_counts-id', loose: 0, quantity: 3 },
                2,
            ),
        ]);

        expect(items[0]?.data.expected).toEqual({ USD: 3200 });
        expect(items[1]?.data.loose).toBe(false);
        expect(items.map((item) => item.device_ts)).toEqual([
            '2026-12-14T18:00:00.000Z',
            '2026-12-14T18:00:00.000Z',
        ]);
    });

    it('sends a count without expected cash as null, and a cash event at its own time', () => {
        expect(
            toUploadItems([
                write('shift_counts', { kind: 'open', expected: null }, 1),
            ])[0]?.data.expected,
        ).toBeNull();
        expect(
            toUploadItems([
                write(
                    'cash_events',
                    {
                        kind: 'drop',
                        device_created_at: '2026-12-14T12:00:00.000Z',
                    },
                    1,
                ),
            ])[0]?.device_ts,
        ).toBe('2026-12-14T12:00:00.000Z');
    });

    it("opens a shift with the shift's own time", () => {
        expect(
            toUploadItems([
                write(
                    'shifts',
                    { device_created_at: '2026-12-14T08:00:00.000Z' },
                    1,
                ),
                write('shift_counts', { kind: 'open', expected: null }, 2),
            ]).map((item) => item.device_ts),
        ).toEqual(['2026-12-14T08:00:00.000Z', '2026-12-14T08:00:00.000Z']);
    });
});

describe('account payments (CRD-03, ADR 0034)', () => {
    it('sends a payment taken on the till at the time it was taken', () => {
        const [item] = toUploadItems([
            write(
                'account_payments',
                {
                    customer_id: 'c1',
                    amount_minor: 500,
                    occurred_at: '2026-12-14T09:30:00.000Z',
                },
                1,
            ),
        ]);

        expect(item?.device_ts).toBe('2026-12-14T09:30:00.000Z');
    });
});
