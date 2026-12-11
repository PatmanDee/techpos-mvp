import { describe, expect, it } from 'vite-plus/test';
import {
    adjustmentProblem,
    reasonsFor,
    signedQuantity,
} from '../src/stock/adjust';
import {
    pendingChange,
    quantityText,
    signedThousandths,
    stockStatus,
    tillLevels,
    unitsOf,
    type PendingRow,
} from '../src/stock/levels';
import { stockRows } from '../src/stock/list';
import { flagText, stockFlagText } from '../src/receipt/receipt';
import {
    negativeStockMode,
    shortages,
    stockCheck,
} from '../src/stock/shortages';

/*
| Stage 5 slice 2b, ADR 0027 part 8: stock on the till. The level shown is
| the synced level less this till's waiting uploads, worked in exact
| thousandths (never floats). Before Charge, the owner's negative_stock
| setting (POS-09) decides whether a short item warns or blocks. On the
| Stock tab, a till only adds or removes, with the reasons the server
| allows (App\Domain\Stock\AdjustmentReason).
*/

describe('quantities with a sign', () => {
    it('reads synced levels, which may be below zero', () => {
        expect(signedThousandths('-2.000')).toBe(-2000n);
        expect(signedThousandths('12.5')).toBe(12500n);
        expect(signedThousandths('0')).toBe(0n);
    });

    it('refuses anything that is not a decimal quantity', () => {
        expect(() => signedThousandths('1e3')).toThrow(RangeError);
        expect(() => signedThousandths('')).toThrow(RangeError);
    });

    it('writes them back as people read them', () => {
        expect(quantityText(-2000n)).toBe('-2');
        expect(quantityText(-250n)).toBe('-0.25');
        expect(quantityText(12500n)).toBe('12.5');
        expect(quantityText(0n)).toBe('0');
    });

    it('counts a pack as its units, rounded half up to 3 places like the ledger', () => {
        expect(unitsOf('2', '24')).toBe(48000n);
        expect(unitsOf('1', null)).toBe(1000n);
        expect(unitsOf('0.333', '1.5')).toBe(500n); // 0.4995 -> 0.500
        expect(unitsOf('0.333', '1.502')).toBe(500n); // 0.500166 -> 0.500
    });
});

describe('what this till has not uploaded yet', () => {
    const row = (r: Partial<PendingRow>): PendingRow => ({
        kind: 'sale',
        variant_id: 'bread',
        quantity: '1',
        pack_factor: null,
        ...r,
    });

    it('takes a sale out, by the pack', () => {
        expect(pendingChange(row({ quantity: '2', pack_factor: '6' }))).toBe(
            -12000n,
        );
    });

    it('puts a refund back in and a void back in', () => {
        expect(pendingChange(row({ kind: 'refund' }))).toBe(1000n);
        expect(pendingChange(row({ kind: 'void', quantity: '3' }))).toBe(3000n);
    });

    it('moves an adjustment by its signed quantity', () => {
        expect(pendingChange(row({ kind: 'adjustment', quantity: '-2' }))).toBe(
            -2000n,
        );
        expect(
            pendingChange(row({ kind: 'adjustment', quantity: '0.75' })),
        ).toBe(750n);
    });

    it('shows the synced level less the waiting uploads', () => {
        const levels = tillLevels(
            [
                { variant_id: 'bread', quantity: '10.000' },
                { variant_id: 'milk', quantity: '-1.000' },
            ],
            [
                row({ quantity: '3' }),
                row({ kind: 'adjustment', quantity: '-2' }),
                row({ kind: 'refund', variant_id: 'sugar', quantity: '1' }),
                row({ variant_id: null, quantity: '4' }),
            ],
        );

        expect(levels.get('bread')).toBe(5000n);
        expect(levels.get('milk')).toBe(-1000n);
        expect(levels.get('sugar')).toBe(1000n);
        expect(levels.size).toBe(3);
    });
});

describe('stockStatus (INV-06), as the back office reports it', () => {
    it('is below zero under 0', () => {
        expect(stockStatus(-1n, null)).toBe('below');
    });

    it('is out at 0 or with no movement yet', () => {
        expect(stockStatus(0n, '5')).toBe('out');
        expect(stockStatus(undefined, null)).toBe('out');
    });

    it('is low at or below the low-stock level', () => {
        expect(stockStatus(5000n, '5')).toBe('low');
        expect(stockStatus(5001n, '5')).toBe('ok');
        expect(stockStatus(5000n, null)).toBe('ok');
    });
});

describe('shortages before Charge (POS-09)', () => {
    const variants = new Map([
        ['bread', { name: 'Bread', trackStock: true }],
        ['sugar', { name: 'Sugar 2kg', trackStock: true }],
        ['delivery', { name: 'Delivery', trackStock: false }],
    ]);
    const levels = new Map([
        ['bread', 3000n],
        ['delivery', -5000n],
    ]);

    it('adds every line of the same item, packs as units', () => {
        const found = shortages(
            [
                { variantId: 'bread', packFactor: null, quantity: '2' },
                { variantId: 'bread', packFactor: '2', quantity: '1' },
            ],
            variants,
            levels,
        );

        expect(found).toEqual([
            {
                variantId: 'bread',
                name: 'Bread',
                needed: 4000n,
                inStock: 3000n,
            },
        ]);
    });

    it('treats an item never stocked here as none in stock', () => {
        expect(
            shortages(
                [{ variantId: 'sugar', packFactor: null, quantity: '1' }],
                variants,
                levels,
            ),
        ).toEqual([
            {
                variantId: 'sugar',
                name: 'Sugar 2kg',
                needed: 1000n,
                inStock: 0n,
            },
        ]);
    });

    it('skips services, custom amounts and items with enough stock', () => {
        expect(
            shortages(
                [
                    { variantId: 'bread', packFactor: null, quantity: '3' },
                    { variantId: 'delivery', packFactor: null, quantity: '1' },
                    { variantId: null, packFactor: null, quantity: '1' },
                    { variantId: 'unknown', packFactor: null, quantity: '1' },
                ],
                variants,
                levels,
            ),
        ).toEqual([]);
    });

    it('reads the setting, warning when it is missing or unknown', () => {
        expect(negativeStockMode('block')).toBe('block');
        expect(negativeStockMode('allow')).toBe('allow');
        expect(negativeStockMode(null)).toBe('warn');
        expect(negativeStockMode('sometimes')).toBe('warn');
    });

    it('warns, blocks or lets the sale go as the owner chose', () => {
        const short = [
            { variantId: 'b', name: 'B', needed: 1000n, inStock: 0n },
        ];

        expect(stockCheck('warn', short, true)).toBe('warn');
        expect(stockCheck('block', short, true)).toBe('block');
        expect(stockCheck('allow', short, true)).toBe('go');
        expect(stockCheck('block', [], true)).toBe('go');
    });

    it('lets every sale go until the till has stock to check against', () => {
        const short = [
            { variantId: 'b', name: 'B', needed: 1000n, inStock: 0n },
        ];

        expect(stockCheck('block', short, false)).toBe('go');
    });
});

describe('adjusting on the till (INV-03): add or remove only', () => {
    it('offers the reasons that go each way', () => {
        expect(reasonsFor('add')).toEqual(['opening', 'correction', 'other']);
        expect(reasonsFor('remove')).toEqual([
            'damaged',
            'expired',
            'theft',
            'own_use',
            'correction',
            'other',
        ]);
    });

    const base = {
        direction: 'remove' as const,
        reason: 'damaged',
        quantity: '2',
        unit: 'each',
        note: '',
    };

    it('accepts a whole number of items sold each', () => {
        expect(adjustmentProblem(base)).toBeNull();
    });

    it('needs a reason that goes that way', () => {
        expect(adjustmentProblem({ ...base, reason: null })).toBe(
            'stock.adjust.chooseReason',
        );
        expect(
            adjustmentProblem({ ...base, direction: 'add', reason: 'damaged' }),
        ).toBe('stock.adjust.chooseReason');
    });

    it('needs a quantity above zero, whole for items sold each', () => {
        expect(adjustmentProblem({ ...base, quantity: '' })).toBe(
            'stock.adjust.quantity',
        );
        expect(adjustmentProblem({ ...base, quantity: '0' })).toBe(
            'stock.adjust.quantity',
        );
        expect(adjustmentProblem({ ...base, quantity: '1.5' })).toBe(
            'stock.adjust.whole',
        );
        expect(
            adjustmentProblem({ ...base, quantity: '1.5', unit: 'kg' }),
        ).toBeNull();
    });

    it('needs a note for "other"', () => {
        expect(
            adjustmentProblem({ ...base, reason: 'other', note: '  ' }),
        ).toBe('stock.adjust.noteNeeded');
        expect(
            adjustmentProblem({ ...base, reason: 'other', note: 'Sample' }),
        ).toBeNull();
    });

    it('stores the change with its sign', () => {
        expect(signedQuantity('remove', '2')).toBe('-2');
        expect(signedQuantity('add', '0.25')).toBe('0.25');
    });
});

describe('the Stock tab list', () => {
    const items = [
        {
            id: 'b',
            name: 'Bread',
            sku: 'BRD',
            trackStock: true,
            lowStockAt: '5',
        },
        {
            id: 'm',
            name: 'Milk 2L',
            sku: 'MLK',
            trackStock: true,
            lowStockAt: null,
        },
        {
            id: 'c',
            name: 'Cement',
            sku: 'CEM',
            trackStock: true,
            lowStockAt: null,
        },
        {
            id: 'd',
            name: 'Delivery',
            sku: 'DEL',
            trackStock: false,
            lowStockAt: null,
        },
    ];
    const levels = new Map([
        ['b', 4000n],
        ['m', -1000n],
    ]);
    const names = (rows: { item: { name: string } }[]) =>
        rows.map((r) => r.item.name);

    it('lists items that keep stock, by name', () => {
        expect(names(stockRows(items, levels, '', 'all'))).toEqual([
            'Bread',
            'Cement',
            'Milk 2L',
        ]);
    });

    it('filters by status', () => {
        expect(names(stockRows(items, levels, '', 'low'))).toEqual(['Bread']);
        expect(names(stockRows(items, levels, '', 'out'))).toEqual(['Cement']);
        expect(names(stockRows(items, levels, '', 'below'))).toEqual([
            'Milk 2L',
        ]);
    });

    it('finds by name, SKU or barcode', () => {
        expect(names(stockRows(items, levels, 'milk', 'all'))).toEqual([
            'Milk 2L',
        ]);
        expect(names(stockRows(items, levels, 'cem', 'all'))).toEqual([
            'Cement',
        ]);
        expect(
            names(
                stockRows(
                    items,
                    levels,
                    '6001234567890',
                    'all',
                    new Set(['b']),
                ),
            ),
        ).toEqual(['Bread']);
    });
});

describe('flags in plain words', () => {
    it('explains a sale flagged for going below zero', () => {
        expect(flagText('stock_below_zero')).toContain('below zero');
    });

    it("explains a till adjustment's flags", () => {
        expect(stockFlagText('approval_missing')).toContain('approval');
        expect(stockFlagText('something_new')).toContain('something_new');
    });
});
