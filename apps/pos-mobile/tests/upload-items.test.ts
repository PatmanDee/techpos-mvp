import { describe, expect, it } from 'vite-plus/test';
import {
    flaggedSales,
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
