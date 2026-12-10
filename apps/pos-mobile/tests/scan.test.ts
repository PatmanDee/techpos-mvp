import { describe, expect, it } from 'vite-plus/test';
import { buildCatalogue, type CatalogueRows } from '../src/catalogue/build';
import {
    barcodeCandidates,
    cleanScan,
    repeatGuard,
    resolveScan,
    splitScans,
} from '../src/scan/resolve';

/**
 * POS-02, ADR 0025 slice 7: what a scanner or the camera reads, looked up
 * in the synced catalogue on the till, offline.
 */
const rows: CatalogueRows = {
    products: [
        {
            id: 'p-cola',
            name: 'Coca Cola 2L',
            category_id: null,
            tax_category: 'standard',
            tile_colour: null,
            tile_shape: null,
        },
        {
            id: 'p-shirt',
            name: 'T-shirt',
            category_id: null,
            tax_category: 'standard',
            tile_colour: null,
            tile_shape: null,
        },
        {
            id: 'p-meat',
            name: 'Beef',
            category_id: null,
            tax_category: 'standard',
            tile_colour: null,
            tile_shape: null,
        },
    ],
    variants: [
        {
            id: 'v-cola',
            product_id: 'p-cola',
            name: null,
            sku: 'COLA2',
            unit: 'each',
            open_price: 0,
        },
        {
            id: 'v-shirt-s',
            product_id: 'p-shirt',
            name: 'Small',
            sku: 'TS-S',
            unit: 'each',
            open_price: 0,
        },
        {
            id: 'v-shirt-m',
            product_id: 'p-shirt',
            name: 'Medium',
            sku: 'TS-M',
            unit: 'each',
            open_price: 0,
        },
        {
            id: 'v-meat',
            product_id: 'p-meat',
            name: null,
            sku: 'BEEF',
            unit: 'kg',
            open_price: 1,
        },
    ],
    packs: [
        { id: 'k-cola6', variant_id: 'v-cola', name: '6-pack', factor: '6' },
    ],
    categories: [],
};
const catalogue = buildCatalogue(rows);

describe('cleanScan', () => {
    it('drops the Enter, Tab and spaces a scanner adds', () => {
        expect(cleanScan(' 6001234567890\r\n')).toBe('6001234567890');
        expect(cleanScan('\t5449000000996\t')).toBe('5449000000996');
    });

    it('keeps letters and dashes of Code 128 and SKUs', () => {
        expect(cleanScan('TS-M')).toBe('TS-M');
    });

    it('drops other control characters (a GS1 group separator)', () => {
        expect(cleanScan('0105449000000996\u001d10ABC')).toBe(
            '010544900000099610ABC',
        );
    });

    it('gives null for nothing, or for more than a barcode could be', () => {
        expect(cleanScan('  \r')).toBeNull();
        expect(cleanScan('1'.repeat(49))).toBeNull();
    });
});

describe('splitScans', () => {
    it('takes each code a scanner ended with Enter or Tab', () => {
        expect(splitScans('123456\n7890123\tabc')).toEqual({
            codes: ['123456', '7890123'],
            rest: 'abc',
        });
    });

    it('leaves a code still arriving', () => {
        expect(splitScans('60012')).toEqual({ codes: [], rest: '60012' });
    });

    it('ignores empty codes between two Enters', () => {
        expect(splitScans('\r\n\r\n')).toEqual({ codes: [], rest: '' });
    });
});

describe('barcodeCandidates', () => {
    it('tries a UPC-A code as its EAN-13 form too', () => {
        expect(barcodeCandidates('049000028911')).toEqual([
            '049000028911',
            '0049000028911',
        ]);
    });

    it('tries an EAN-13 code with a leading zero as UPC-A too', () => {
        expect(barcodeCandidates('0049000028911')).toEqual([
            '0049000028911',
            '049000028911',
        ]);
    });

    it('tries anything else as it is', () => {
        expect(barcodeCandidates('6001234567890')).toEqual(['6001234567890']);
        expect(barcodeCandidates('TS-M')).toEqual(['TS-M']);
    });
});

describe('resolveScan', () => {
    it('adds a single by its barcode', () => {
        const r = resolveScan(
            '6001',
            { barcodes: [{ variantId: 'v-cola', packId: null }], skus: [] },
            catalogue,
        );

        expect(r).toMatchObject({
            kind: 'add',
            variant: { id: 'v-cola' },
            packId: null,
        });
    });

    it('adds a pack by the pack barcode (its factor is the quantity)', () => {
        const r = resolveScan(
            '6002',
            {
                barcodes: [{ variantId: 'v-cola', packId: 'k-cola6' }],
                skus: [],
            },
            catalogue,
        );

        expect(r).toMatchObject({ kind: 'add', packId: 'k-cola6' });
    });

    it('asks for the price of an open-price item', () => {
        const r = resolveScan(
            '2001',
            { barcodes: [{ variantId: 'v-meat', packId: null }], skus: [] },
            catalogue,
        );

        expect(r).toMatchObject({ kind: 'price', variant: { id: 'v-meat' } });
    });

    it('falls back to an exact SKU when no barcode matches', () => {
        const r = resolveScan(
            'TS-M',
            { barcodes: [], skus: ['v-shirt-m'] },
            catalogue,
        );

        expect(r).toMatchObject({ kind: 'add', variant: { id: 'v-shirt-m' } });
    });

    it('opens a picker when the till briefly has two matches (a barcode moving in a sync)', () => {
        const r = resolveScan(
            '7001',
            {
                barcodes: [
                    { variantId: 'v-shirt-s', packId: null },
                    { variantId: 'v-shirt-m', packId: null },
                ],
                skus: [],
            },
            catalogue,
        );

        expect(r.kind).toBe('choose');
        expect(
            r.kind === 'choose' && r.options.map((o) => o.variant.id),
        ).toEqual(['v-shirt-s', 'v-shirt-m']);
    });

    it('treats the same match found twice as one', () => {
        const r = resolveScan(
            '049000028911',
            {
                barcodes: [
                    { variantId: 'v-cola', packId: null },
                    { variantId: 'v-cola', packId: null },
                ],
                skus: ['v-cola'],
            },
            catalogue,
        );

        expect(r.kind).toBe('add');
    });

    it('says a code it does not know is unknown', () => {
        expect(
            resolveScan('999', { barcodes: [], skus: [] }, catalogue),
        ).toEqual({ kind: 'unknown', code: '999' });
    });

    it('says when the barcode is known but the product is not for sale on this till', () => {
        expect(
            resolveScan(
                '555',
                { barcodes: [{ variantId: 'v-gone', packId: null }], skus: [] },
                catalogue,
            ),
        ).toEqual({ kind: 'notForSale', code: '555' });
    });

    it('never adds a single for a pack the till does not sell (it would charge the wrong quantity)', () => {
        const r = resolveScan(
            '6003',
            {
                barcodes: [{ variantId: 'v-cola', packId: 'k-gone' }],
                skus: [],
            },
            catalogue,
        );

        expect(r).toEqual({ kind: 'notForSale', code: '6003' });
    });
});

describe('repeatGuard', () => {
    it('ignores the same code read again within the window', () => {
        const accept = repeatGuard(1500);

        expect(accept('6001', 0)).toBe(true);
        expect(accept('6001', 400)).toBe(false);
        expect(accept('6001', 1400)).toBe(false);
    });

    it('takes the same code again once the camera has left it for the window', () => {
        const accept = repeatGuard(1500);

        expect(accept('6001', 0)).toBe(true);
        expect(accept('6001', 1000)).toBe(false);
        // Still in view at 1000, so the window runs from there.
        expect(accept('6001', 2400)).toBe(false);
        expect(accept('6001', 4000)).toBe(true);
    });

    it('takes a different code at once', () => {
        const accept = repeatGuard(1500);

        expect(accept('6001', 0)).toBe(true);
        expect(accept('6002', 100)).toBe(true);
        expect(accept('6001', 200)).toBe(true);
    });
});
