import { describe, expect, it } from 'vite-plus/test';
import {
    firstImages,
    isWebp,
    planThumbs,
    thumbName,
    thumbPath,
} from '../src/catalogue/thumbs';

/**
 * PRD-15, ADR 0025 slice 7: a product whose tile is its image shows the
 * first image's thumbnail, kept on the phone for offline use. A file is
 * named for the image and its version, so a changed image downloads again
 * and an old file is removed.
 */
describe('thumbName', () => {
    it('names the file for the image and its version', () => {
        expect(
            thumbName(
                '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b',
                '2026-12-10 12:03:04.567+00',
            ),
        ).toBe('0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b-2026121012030456700.webp');
    });

    it('keeps only safe characters, whatever the row holds', () => {
        expect(thumbName('../../x', '2026/../12')).toBe('x-202612.webp');
    });
});

describe('thumbPath', () => {
    it('is the device API route for the thumbnail', () => {
        expect(thumbPath('abc')).toBe('/api/v1/catalogue/images/abc/thumb');
    });
});

describe('firstImages', () => {
    it('takes the lowest position per product, the id breaking a tie', () => {
        expect(
            firstImages([
                { id: 'b', product_id: 'p1', position: 2, updated_at: 't' },
                { id: 'c', product_id: 'p1', position: 1, updated_at: 't' },
                { id: 'a', product_id: 'p1', position: 1, updated_at: 't' },
                { id: 'd', product_id: 'p2', position: 3, updated_at: 'u' },
            ]),
        ).toEqual([
            { productId: 'p1', imageId: 'a', file: 'a-.webp' },
            { productId: 'p2', imageId: 'd', file: 'd-.webp' },
        ]);
    });
});

describe('planThumbs', () => {
    const wanted = [
        { productId: 'p1', imageId: 'a', file: 'a-1.webp' },
        { productId: 'p2', imageId: 'b', file: 'b-1.webp' },
    ];

    it('downloads what is missing and uses what is there', () => {
        const plan = planThumbs(wanted, ['a-1.webp']);

        expect(plan.download).toEqual([wanted[1]]);
        expect(plan.ready).toEqual(new Map([['p1', 'a-1.webp']]));
        expect(plan.remove).toEqual([]);
    });

    it('removes files no tile needs: an old version, a removed image, a half download', () => {
        const plan = planThumbs(wanted, [
            'a-0.webp',
            'a-1.webp',
            'b-1.webp',
            'z-9.webp',
            'b-1.webp.part',
        ]);

        expect(plan.download).toEqual([]);
        expect(plan.remove).toEqual(['a-0.webp', 'z-9.webp', 'b-1.webp.part']);
    });

    it('with no image tiles left, removes every file', () => {
        expect(planThumbs([], ['a-1.webp']).remove).toEqual(['a-1.webp']);
    });
});

describe('isWebp', () => {
    it('accepts a WebP file', () => {
        const bytes = new Uint8Array([
            0x52, 0x49, 0x46, 0x46, 1, 2, 3, 4, 0x57, 0x45, 0x42, 0x50, 0,
        ]);

        expect(isWebp(bytes)).toBe(true);
    });

    it('refuses anything else, such as an error page saved by mistake', () => {
        expect(isWebp(new TextEncoder().encode('{"status":404}'))).toBe(false);
        expect(isWebp(new Uint8Array([0x52, 0x49]))).toBe(false);
    });
});
