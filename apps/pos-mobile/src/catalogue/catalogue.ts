import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useRows } from '../db/hooks';
import {
    buildCatalogue,
    type Catalogue,
    type Category,
    type PackRow,
    type ProductRow,
    type VariantRow,
} from './build';
import { barcodeCandidates, type ScanHits } from '../scan/resolve';
import { ftsQuery, likePatterns } from './search';

export type { Catalogue, Category, Pack, Product, Variant } from './build';

/**
 * The synced catalogue as the Sell screen uses it (ADR 0025 section 7):
 * products with their variants, packs and categories, plus a local search
 * index built from them. Everything here works offline.
 */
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
        'SELECT id, name FROM categories',
        [],
        500,
    );

    return useMemo(
        () => buildCatalogue({ products, variants, packs, categories }),
        [products, variants, packs, categories],
    );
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

/**
 * POS-02: the barcode rows for any form of a scanned code (UPC-A and
 * EAN-13), then the variants whose SKU is exactly the code. Every match
 * is returned: barcodes are unique per business, so more than one only
 * happens while a sync is moving a barcode, and the cashier then chooses.
 */
export async function scanHits(
    db: PowerSyncDatabase,
    code: string,
): Promise<ScanHits> {
    const forms = barcodeCandidates(code);
    const barcodes = await db.getAll<{
        variant_id: string;
        pack_id: string | null;
    }>(
        `SELECT variant_id, pack_id FROM variant_barcodes
         WHERE barcode IN (${forms.map(() => '?').join(', ')}) ORDER BY barcode, id LIMIT 10`,
        forms,
    );

    if (barcodes.length > 0) {
        return {
            barcodes: barcodes.map((r) => ({
                variantId: r.variant_id,
                packId: r.pack_id,
            })),
            skus: [],
        };
    }

    const skus = await db.getAll<{ id: string }>(
        'SELECT id FROM product_variants WHERE sku = ? ORDER BY position, id LIMIT 10',
        [code],
    );

    return { barcodes: [], skus: skus.map((r) => r.id) };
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
