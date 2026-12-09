import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useRows } from '../db/hooks';
import { ftsQuery, likePatterns } from './search';

/**
 * The synced catalogue as the Sell screen uses it (ADR 0025 section 7):
 * products with their variants, packs and categories, plus a local search
 * index built from them. Everything here works offline.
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
    categories: Category[];
};

type ProductRow = {
    id: string;
    name: string;
    category_id: string | null;
    tax_category: string | null;
    tile_colour: string | null;
    tile_shape: string | null;
};

type VariantRow = {
    id: string;
    product_id: string;
    name: string | null;
    sku: string;
    unit: string | null;
    open_price: number | null;
};

type PackRow = { id: string; variant_id: string; name: string; factor: string };

export function useCatalogue(db: PowerSyncDatabase): Catalogue {
    const products = useRows<ProductRow>(
        db,
        'SELECT id, name, category_id, tax_category, tile_colour, tile_shape FROM products WHERE available_for_sale = 1 ORDER BY name COLLATE NOCASE',
        [],
        500,
    );
    const variants = useRows<VariantRow>(
        db,
        'SELECT id, product_id, name, sku, unit, open_price FROM product_variants ORDER BY position, name',
        [],
        500,
    );
    const packs = useRows<PackRow>(
        db,
        'SELECT id, variant_id, name, factor FROM variant_packs WHERE sold = 1',
        [],
        500,
    );
    const categories = useRows<Category>(
        db,
        'SELECT id, name FROM categories ORDER BY name COLLATE NOCASE',
        [],
        500,
    );

    return useMemo(() => {
        const byProduct = new Map<string, Variant[]>();
        const variantById = new Map<string, Variant>();

        for (const row of variants) {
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

        const list: Product[] = products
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

        return {
            products: list,
            byId: new Map(list.map((p) => [p.id, p])),
            variants: variantById,
            packs: new Map(
                packs.map((p) => [
                    p.id,
                    {
                        id: p.id,
                        variantId: p.variant_id,
                        name: p.name,
                        factor: p.factor,
                    },
                ]),
            ),
            categories: categories.filter((c) =>
                list.some((p) => p.categoryId === c.id),
            ),
        };
    }, [products, variants, packs, categories]);
}

/* ---- Search (POS-01) ---------------------------------------------------- */

export type SearchMode = 'fts' | 'plain';

/**
 * A local search table, outside PowerSync's schema, rebuilt from the synced
 * rows in one statement whenever the catalogue changes. FTS5 when the
 * SQLite build has it; otherwise a plain table searched with LIKE.
 */
async function createSearchTable(db: PowerSyncDatabase): Promise<SearchMode> {
    try {
        await db.execute(
            "CREATE VIRTUAL TABLE IF NOT EXISTS catalogue_search USING fts5(variant_id UNINDEXED, words, tokenize = 'unicode61 remove_diacritics 2')",
        );

        return 'fts';
    } catch {
        await db.execute(
            'CREATE TABLE IF NOT EXISTS catalogue_search_plain (variant_id TEXT PRIMARY KEY, words TEXT NOT NULL)',
        );

        return 'plain';
    }
}

const SEARCH_WORDS = `SELECT v.id,
        lower(p.name || ' ' || coalesce(v.name, '') || ' ' || v.sku || ' ' ||
              coalesce((SELECT group_concat(b.barcode, ' ') FROM variant_barcodes b WHERE b.variant_id = v.id), ''))
    FROM product_variants v JOIN products p ON p.id = v.product_id
    WHERE p.available_for_sale = 1`;

async function rebuildSearch(
    db: PowerSyncDatabase,
    mode: SearchMode,
): Promise<void> {
    const table =
        mode === 'fts' ? 'catalogue_search' : 'catalogue_search_plain';

    await db.writeTransaction(async (tx) => {
        await tx.execute(`DELETE FROM ${table}`);
        await tx.execute(
            `INSERT INTO ${table} (variant_id, words) ${SEARCH_WORDS}`,
        );
    });
}

/** Keeps the search table in step with the catalogue; null until ready. */
export function useSearchIndex(
    db: PowerSyncDatabase,
    catalogue: Catalogue,
): SearchMode | null {
    const [mode, setMode] = useState<SearchMode | null>(null);
    const barcodes = useRows<{ n: number; last: string | null }>(
        db,
        'SELECT count(*) AS n, max(id) AS last FROM variant_barcodes',
        [],
        1000,
    );
    const ready = useRef<SearchMode | null>(null);

    useEffect(() => {
        let cancelled = false;
        const timer = setTimeout(() => {
            void (async () => {
                ready.current ??= await createSearchTable(db);
                await rebuildSearch(db, ready.current);

                if (!cancelled) {
                    setMode(ready.current);
                }
            })().catch(() => undefined);
        }, 400);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [db, catalogue, barcodes]);

    return mode;
}

/** Variant ids matching the words typed, best first. */
export async function searchVariants(
    db: PowerSyncDatabase,
    mode: SearchMode,
    text: string,
    limit = 60,
): Promise<string[]> {
    if (mode === 'fts') {
        const query = ftsQuery(text);

        if (query === null) {
            return [];
        }

        const rows = await db.getAll<{ variant_id: string }>(
            'SELECT variant_id FROM catalogue_search WHERE catalogue_search MATCH ? ORDER BY rank LIMIT ?',
            [query, limit],
        );

        return rows.map((r) => r.variant_id);
    }

    const patterns = likePatterns(text);

    if (patterns.length === 0) {
        return [];
    }

    const rows = await db.getAll<{ variant_id: string }>(
        `SELECT variant_id FROM catalogue_search_plain WHERE ${patterns.map(() => 'words LIKE ?').join(' AND ')} LIMIT ?`,
        [...patterns, limit],
    );

    return rows.map((r) => r.variant_id);
}

/** POS-02: an exact barcode, for a single or a pack. */
export async function findBarcode(
    db: PowerSyncDatabase,
    barcode: string,
): Promise<{ variantId: string; packId: string | null } | null> {
    const row = await db.getOptional<{
        variant_id: string;
        pack_id: string | null;
    }>(
        'SELECT variant_id, pack_id FROM variant_barcodes WHERE barcode = ? LIMIT 1',
        [barcode.trim()],
    );

    return row === null
        ? null
        : { variantId: row.variant_id, packId: row.pack_id };
}

/**
 * POS-03: Favourites are the items this till sells most often, so they
 * need no setting up and work offline.
 */
export function useFavourites(
    db: PowerSyncDatabase,
    deviceId: string,
): string[] {
    const rows = useRows<{ item_id: string }>(
        db,
        `SELECT l.item_id FROM sale_lines l JOIN sales s ON s.id = l.sale_id
         WHERE s.device_id = ? AND l.item_id IS NOT NULL
         GROUP BY l.item_id ORDER BY count(*) DESC LIMIT 24`,
        [deviceId],
        2000,
    );

    return useMemo(() => rows.map((r) => r.item_id), [rows]);
}
