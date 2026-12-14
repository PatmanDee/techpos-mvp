import { describe, expect, it } from 'vite-plus/test';
import {
    countLabel,
    countLines,
    countList,
    countProblem,
    countTabOn,
    entryText,
    entryToSet,
    hiddenLevels,
    openCounts,
    progress,
    type CountEntryRow,
    type CountItemRow,
} from '../src/count/count';
import { resolveCountScan } from '../src/count/scan';
import { countFlagText } from '../src/receipt/receipt';
import { mayCount, rightsOf, seesBlindLevels } from '../src/till/rights';
import {
    countEntryRun,
    flaggedCountEntries,
    flaggedSales,
    toUploadItems,
    type QueuedWrite,
} from '../src/sync/upload-items';

/*
| Stage 5 slice 4b, ADR 0029 part 4b (CNT-02, CNT-03, CNT-04): counting
| stock on the till. Entries add up across people within an item's current
| round, as App\Domain\Stock\StockCountReport adds them; "your count" is the
| person's own share, changed by saving the difference. Entries upload in
| batches, each with its own till time.
*/

const COUNT = 'count-1';
const ME = 'm-me';
const THEM = 'm-them';

function item(variant: string, round = 1, added = 0): CountItemRow {
    return {
        count_id: COUNT,
        variant_id: variant,
        round,
        added_during_count: added,
    };
}

function entry(
    variant: string,
    quantity: string,
    extra: Partial<CountEntryRow> = {},
): CountEntryRow {
    return {
        count_id: COUNT,
        variant_id: variant,
        round: 1,
        quantity,
        membership_id: ME,
        flag: null,
        created_at: '2026-12-14T08:00:00Z',
        ...extra,
    };
}

describe('the counts on the till', () => {
    it('labels a count as the back office does', () => {
        expect(countLabel(12)).toBe('CNT-000012');
    });

    it('lists counts being counted first, then those in review, oldest first', () => {
        const counts = [
            { number: 3, status: 'review' },
            { number: 2, status: 'counting' },
            { number: 1, status: 'counting' },
            { number: 4, status: 'posted' },
        ];

        expect(openCounts(counts).map((c) => c.number)).toEqual([1, 2, 3]);
    });
});

describe('adding up entries (CNT-02, CNT-03)', () => {
    it("adds everyone's entries in the round, and the person's own", () => {
        const lines = countLines(
            COUNT,
            [item('bread'), item('milk')],
            [
                entry('bread', '4'),
                entry('bread', '2', { membership_id: THEM }),
                entry('bread', '-1'),
            ],
            ME,
        );

        expect(lines.get('bread')).toMatchObject({
            total: 5000n,
            mine: 3000n,
            waiting: 0,
        });
        expect(lines.get('milk')).toMatchObject({ total: null, mine: null });
        expect(progress(lines.values())).toEqual({ counted: 1, total: 2 });
    });

    it('ignores flagged entries, earlier rounds and other counts', () => {
        const lines = countLines(
            COUNT,
            [item('bread', 2)],
            [
                entry('bread', '9', { round: 1 }),
                entry('bread', '5', { round: 2, flag: 'late' }),
                entry('bread', '3', { round: 2 }),
                entry('bread', '7', { round: 2, count_id: 'other' }),
            ],
            ME,
        );

        expect(lines.get('bread')).toMatchObject({
            round: 2,
            total: 3000n,
            mine: 3000n,
        });
    });

    it('takes zero as a count: "none here" is counted', () => {
        const lines = countLines(
            COUNT,
            [item('bread')],
            [entry('bread', '0')],
            ME,
        );

        expect(lines.get('bread')?.total).toBe(0n);
        expect(progress(lines.values()).counted).toBe(1);
    });

    it('shows an item this till counted outside the list as added, and its waiting entries', () => {
        const lines = countLines(
            COUNT,
            [item('bread')],
            [
                entry('nails', '2', { created_at: null }),
                entry('nails', '1', { created_at: null }),
            ],
            ME,
        );

        expect(lines.get('nails')).toMatchObject({
            added: true,
            round: 1,
            total: 3000n,
            waiting: 2,
        });
    });

    it('filters and finds by name, SKU or barcode match, in name order', () => {
        const lines = countLines(
            COUNT,
            [item('bread'), item('milk'), item('nails')],
            [entry('milk', '1')],
            ME,
        );
        const items = new Map([
            ['bread', { id: 'bread', name: 'Bread', sku: 'BRD' }],
            ['milk', { id: 'milk', name: 'Milk 2L', sku: 'MLK' }],
            ['nails', { id: 'nails', name: 'Nails', sku: 'NLS' }],
        ]);
        const names = (rows: { item: { name: string } }[]) =>
            rows.map((r) => r.item.name);

        expect(names(countList(lines, items, '', 'all'))).toEqual([
            'Bread',
            'Milk 2L',
            'Nails',
        ]);
        expect(names(countList(lines, items, '', 'todo'))).toEqual([
            'Bread',
            'Nails',
        ]);
        expect(names(countList(lines, items, '', 'done'))).toEqual(['Milk 2L']);
        expect(names(countList(lines, items, 'nls', 'all'))).toEqual(['Nails']);
        expect(
            names(countList(lines, items, '600123', 'all', new Set(['bread']))),
        ).toEqual(['Bread']);
    });
});

describe('"your count" (CNT-03)', () => {
    it("saves the difference, so other people's entries stay", () => {
        expect(entryToSet(5000n, 3000n)).toBe(-2000n);
        expect(entryToSet(3000n, 5000n)).toBe(2000n);
        expect(entryToSet(3000n, 3000n)).toBeNull();
    });

    it('saves a first count of zero', () => {
        expect(entryToSet(null, 0n)).toBe(0n);
        expect(entryToSet(null, 4000n)).toBe(4000n);
    });

    it('writes signed quantities as the server takes them', () => {
        expect(entryText(-2000n)).toBe('-2');
        expect(entryText(250n)).toBe('0.25');
        expect(entryText(0n)).toBe('0');
        expect(entryText(-1500n)).toBe('-1.5');
    });

    it('checks a typed amount: more than zero to add, whole for items sold each', () => {
        expect(countProblem('3', 'each', 'add')).toBeNull();
        expect(countProblem('0', 'each', 'add')).toBe('count.problem.quantity');
        expect(countProblem('0', 'each', 'set')).toBeNull();
        expect(countProblem('1.5', 'each', 'set')).toBe('count.problem.whole');
        expect(countProblem('1.5', 'kg', 'add')).toBeNull();
        expect(countProblem('2.', 'kg', 'add')).toBeNull();
        expect(countProblem('', 'kg', 'add')).toBe('count.problem.quantity');
        expect(countProblem('1e3', 'kg', 'add')).toBe('count.problem.quantity');
    });
});

describe('scanning to count (CNT-02)', () => {
    const items = new Map([
        ['bread', { trackStock: true }],
        ['milk', { trackStock: true }],
        ['delivery', { trackStock: false }],
    ]);
    const packs = new Map([['case', '24']]);

    it('adds one of a single item', () => {
        expect(
            resolveCountScan(
                '6001',
                { barcodes: [{ variantId: 'bread', packId: null }], skus: [] },
                items,
                packs,
            ),
        ).toEqual({
            kind: 'add',
            variantId: 'bread',
            units: 1000n,
            packFactor: null,
        });
    });

    it("adds a pack's units, sold or not", () => {
        expect(
            resolveCountScan(
                '6002',
                {
                    barcodes: [{ variantId: 'bread', packId: 'case' }],
                    skus: [],
                },
                items,
                packs,
            ),
        ).toMatchObject({
            kind: 'add',
            variantId: 'bread',
            units: 24000n,
            packFactor: '24',
        });
    });

    it('finds an exact SKU when no barcode matches', () => {
        expect(
            resolveCountScan(
                'BRD',
                { barcodes: [], skus: ['bread'] },
                items,
                packs,
            ),
        ).toMatchObject({
            kind: 'add',
            variantId: 'bread',
        });
    });

    it('says when an item keeps no stock, or the code is unknown', () => {
        expect(
            resolveCountScan(
                '7',
                {
                    barcodes: [{ variantId: 'delivery', packId: null }],
                    skus: [],
                },
                items,
                packs,
            ),
        ).toEqual({ kind: 'notStocked', code: '7' });
        expect(
            resolveCountScan('8', { barcodes: [], skus: [] }, items, packs),
        ).toEqual({
            kind: 'unknown',
            code: '8',
        });
        expect(
            resolveCountScan(
                '9',
                {
                    barcodes: [{ variantId: 'bread', packId: 'gone' }],
                    skus: [],
                },
                items,
                packs,
            ),
        ).toEqual({ kind: 'unknown', code: '9' });
    });

    it('lets the person choose when two items match', () => {
        expect(
            resolveCountScan(
                'MIX',
                { barcodes: [], skus: ['bread', 'milk'] },
                items,
                packs,
            ),
        ).toEqual({
            kind: 'choose',
            code: 'MIX',
            variantIds: ['bread', 'milk'],
        });
    });
});

describe('who counts and who sees levels (CNT-04, EMP-05)', () => {
    const clerk = rightsOf({ permissions: '["stock.count"]', limits: null });
    const manager = rightsOf({
        permissions: '["stock.count","stock.adjust"]',
        limits: null,
    });
    const cashier = rightsOf({ permissions: '["sales.create"]', limits: null });

    it('needs stock.count to count, with no PIN route', () => {
        expect(mayCount(clerk)).toBe(true);
        expect(mayCount(cashier)).toBe(false);
    });

    it('shows the Count tab only with the flag, the module, the right and an open count', () => {
        const on = {
            flag: true,
            inventory: true,
            mayCount: true,
            openCounts: 1,
        };

        expect(countTabOn(on)).toBe(true);
        expect(countTabOn({ ...on, flag: false })).toBe(false);
        expect(countTabOn({ ...on, inventory: false })).toBe(false);
        expect(countTabOn({ ...on, mayCount: false })).toBe(false);
        expect(countTabOn({ ...on, openCounts: 0 })).toBe(false);
    });

    it('hides levels of items in an open blind count from people who may not adjust stock', () => {
        const counts = [
            { id: 'blind', blind: 1, status: 'counting' },
            { id: 'open', blind: 0, status: 'counting' },
        ];
        const listed = [
            { count_id: 'blind', variant_id: 'bread' },
            { count_id: 'open', variant_id: 'milk' },
        ];

        expect(seesBlindLevels(clerk)).toBe(false);
        expect([
            ...hiddenLevels(counts, listed, seesBlindLevels(clerk)),
        ]).toEqual(['bread']);
        expect(
            hiddenLevels(counts, listed, seesBlindLevels(manager)).size,
        ).toBe(0);
    });
});

describe('uploading entries (ADR 0006)', () => {
    const write = (
        table: string,
        id: string,
        data: Record<string, unknown>,
    ): QueuedWrite => ({
        op: 'PUT' as QueuedWrite['op'],
        table,
        id,
        opData: data,
        clientId: 7,
    });

    it('sends each entry with its own till time', () => {
        const items = toUploadItems([
            write('stock_count_entries', 'e1', {
                occurred_at: '2026-12-14T07:30:00.000Z',
                quantity: '1',
            }),
            write('stock_count_entries', 'e2', {
                occurred_at: '2026-12-14T07:31:00.000Z',
                quantity: '1',
            }),
        ]);

        expect(items.map((i) => i.device_ts)).toEqual([
            '2026-12-14T07:30:00.000Z',
            '2026-12-14T07:31:00.000Z',
        ]);
        expect(items[0]?.idempotency_key).toBe('stock_count_entries:e1:PUT:7');
    });

    it('batches the entries at the front of the queue, never a sale with them', () => {
        expect(
            countEntryRun([
                { table: 'stock_count_entries' },
                { table: 'stock_count_entries' },
            ]),
        ).toBe(2);
        expect(
            countEntryRun([
                { table: 'stock_count_entries' },
                { table: 'sales' },
                { table: 'stock_count_entries' },
            ]),
        ).toBe(1);
        expect(
            countEntryRun([
                { table: 'sales' },
                { table: 'stock_count_entries' },
            ]),
        ).toBe(0);
    });

    it("maps the server's flags and refusals to their entries, never to a sale", () => {
        const crud = [
            write('stock_count_entries', 'e1', {}),
            write('stock_count_entries', 'e2', {}),
        ];
        const flagged = [
            { id: 'e2', reason: 'late' },
            { id: 'e1', reason: 'unknown_count' },
        ];

        expect(flaggedCountEntries(crud, flagged)).toEqual([
            { entryId: 'e2', reason: 'late' },
            { entryId: 'e1', reason: 'unknown_count' },
        ]);
        expect(flaggedSales(crud, flagged)).toEqual([]);
    });

    it('says why an entry did not count, in plain words', () => {
        expect(countFlagText('late')).toBe(
            'The count was posted before this arrived. It was not counted.',
        );
        expect(countFlagText('something_new')).toContain('something_new');
    });
});
