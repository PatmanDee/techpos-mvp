import { describe, expect, it } from 'vite-plus/test';
import { buildCatalogue, type CatalogueRows } from '../src/catalogue/build';

/**
 * POS-03, ADR 0025 slice 5: every synced category gets a chip, whether or
 * not a product on this till is in it yet, in the back office's order.
 */
const rows = (over: Partial<CatalogueRows> = {}): CatalogueRows => ({
    products: [
        {
            id: 'p-cola',
            name: 'Coca Cola 2L',
            category_id: 'c-bev',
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
            unit: null,
            open_price: 0,
        },
    ],
    packs: [],
    categories: [
        { id: 'c-bev', name: 'Beverages' },
        { id: 'c-gro', name: 'Grocery' },
    ],
    ...over,
});

describe('buildCatalogue', () => {
    it('keeps a category no product on the till is in (the slice 5 bug)', () => {
        // The till still had Nutella in its old category, so Grocery had no
        // product and its chip vanished.
        const catalogue = buildCatalogue(rows());

        expect(catalogue.categories.map((c) => c.name)).toEqual([
            'Beverages',
            'Grocery',
        ]);
    });

    it('keeps a category whose products are all off sale or have no variant', () => {
        // Products not for sale never load (the query filters them); a
        // product without a variant is dropped.
        const catalogue = buildCatalogue(
            rows({
                products: [
                    {
                        id: 'p-bare',
                        name: 'No variant yet',
                        category_id: 'c-gro',
                        tax_category: null,
                        tile_colour: null,
                        tile_shape: null,
                    },
                ],
                variants: [],
            }),
        );

        expect(catalogue.products).toEqual([]);
        expect(catalogue.categories.map((c) => c.id)).toEqual([
            'c-bev',
            'c-gro',
        ]);
    });

    it('orders chips as the back office lists them: by name, ignoring case', () => {
        const catalogue = buildCatalogue(
            rows({
                categories: [
                    { id: 'c-3', name: 'zinc paint' },
                    { id: 'c-1', name: 'Bread' },
                    { id: 'c-2', name: 'apples' },
                    { id: 'c-4', name: 'Électrique' },
                ],
            }),
        );

        expect(catalogue.categories.map((c) => c.name)).toEqual([
            'apples',
            'Bread',
            'Électrique',
            'zinc paint',
        ]);
    });

    it('breaks a tie on the name by id, so the order never flickers', () => {
        const catalogue = buildCatalogue(
            rows({
                categories: [
                    { id: 'c-b', name: 'Tools' },
                    { id: 'c-a', name: 'tools' },
                ],
            }),
        );

        expect(catalogue.categories.map((c) => c.id)).toEqual(['c-a', 'c-b']);
    });

    it('counts the items each category has on this till', () => {
        const catalogue = buildCatalogue(rows());

        expect(catalogue.itemsIn.get('c-bev')).toBe(1);
        expect(catalogue.itemsIn.get('c-gro') ?? 0).toBe(0);
    });

    it('still builds products, variants and packs as before', () => {
        const catalogue = buildCatalogue(
            rows({
                packs: [
                    {
                        id: 'k-6',
                        variant_id: 'v-cola',
                        name: 'Six pack',
                        factor: '6',
                    },
                ],
            }),
        );

        expect(catalogue.byId.get('p-cola')?.variants[0]).toEqual({
            id: 'v-cola',
            productId: 'p-cola',
            name: null,
            sku: 'COLA2',
            unit: 'each',
            openPrice: false,
        });
        expect(catalogue.byId.get('p-cola')?.taxCategory).toBe('standard');
        expect(catalogue.packs.get('k-6')?.factor).toBe('6');
    });
});
