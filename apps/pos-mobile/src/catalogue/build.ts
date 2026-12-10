/**
 * The synced catalogue as the Sell screen uses it (ADR 0025 section 7),
 * built from the local rows. Pure, so it is tested on Node.
 */
export type Variant = {
    id: string;
    productId: string;
    name: string | null;
    sku: string;
    unit: string;
    openPrice: boolean;
};

export type Pack = {
    id: string;
    variantId: string;
    name: string;
    factor: string;
};

export type Product = {
    id: string;
    name: string;
    categoryId: string | null;
    taxCategory: string;
    tileColour: string | null;
    tileShape: string | null;
    variants: Variant[];
};

export type Category = { id: string; name: string };

export type Catalogue = {
    products: Product[];
    byId: ReadonlyMap<string, Product>;
    variants: ReadonlyMap<string, Variant>;
    packs: ReadonlyMap<string, Pack>;
    /** Every synced category, in the back office's order (slice 5). */
    categories: Category[];
    /** Products on this till per category id; absent means none. */
    itemsIn: ReadonlyMap<string, number>;
};

export type ProductRow = {
    id: string;
    name: string;
    category_id: string | null;
    tax_category: string | null;
    tile_colour: string | null;
    tile_shape: string | null;
};

export type VariantRow = {
    id: string;
    product_id: string;
    name: string | null;
    sku: string;
    unit: string | null;
    open_price: number | null;
};

export type PackRow = {
    id: string;
    variant_id: string;
    name: string;
    factor: string;
};

export type CatalogueRows = {
    products: readonly ProductRow[];
    variants: readonly VariantRow[];
    packs: readonly PackRow[];
    categories: readonly Category[];
};

const byName = new Intl.Collator('en', { sensitivity: 'base' });

/**
 * The back office lists categories by name (they have no position and no
 * parents). Ties on the name, which differ only in case, go by id so the
 * chip row never reorders itself.
 */
export function compareCategories(a: Category, b: Category): number {
    return (
        byName.compare(a.name, b.name) ||
        (a.id < b.id ? -1 : a.id > b.id ? 1 : 0)
    );
}

export function buildCatalogue(rows: CatalogueRows): Catalogue {
    const byProduct = new Map<string, Variant[]>();
    const variantById = new Map<string, Variant>();

    for (const row of rows.variants) {
        const variant: Variant = {
            id: row.id,
            productId: row.product_id,
            name: row.name,
            sku: row.sku,
            unit: row.unit ?? 'each',
            openPrice: row.open_price === 1,
        };
        variantById.set(variant.id, variant);
        byProduct.set(row.product_id, [
            ...(byProduct.get(row.product_id) ?? []),
            variant,
        ]);
    }

    const products: Product[] = rows.products
        .map((row) => ({
            id: row.id,
            name: row.name,
            categoryId: row.category_id,
            taxCategory: row.tax_category ?? 'standard',
            tileColour: row.tile_colour,
            tileShape: row.tile_shape,
            variants: byProduct.get(row.id) ?? [],
        }))
        .filter((product) => product.variants.length > 0);

    const itemsIn = new Map<string, number>();

    for (const product of products) {
        if (product.categoryId !== null) {
            itemsIn.set(
                product.categoryId,
                (itemsIn.get(product.categoryId) ?? 0) + 1,
            );
        }
    }

    return {
        products,
        byId: new Map(products.map((p) => [p.id, p])),
        variants: variantById,
        packs: new Map(
            rows.packs.map((p) => [
                p.id,
                {
                    id: p.id,
                    variantId: p.variant_id,
                    name: p.name,
                    factor: p.factor,
                },
            ]),
        ),
        // Slice 5: a category stays even when no product on this till is
        // in it, so a sync delay or switched-off products show as an empty
        // category instead of a chip that silently disappears.
        categories: rows.categories
            .map((c) => ({ id: c.id, name: c.name }))
            .sort(compareCategories),
        itemsIn,
    };
}
