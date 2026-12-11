import { stockStatus, type StockStatus } from './levels';

/**
 * The Stock tab's list (ADR 0027 part 8): items that keep stock, found by
 * name, SKU or barcode, filtered by status, by name. Pure, so tested on
 * Node.
 */
export type StockFilter = 'all' | 'low' | 'out' | 'below';

type Item = {
    id: string;
    name: string;
    sku: string;
    trackStock: boolean;
    lowStockAt: string | null;
};

export type StockRow<T extends Item> = {
    item: T;
    level: bigint | undefined;
    status: StockStatus;
};

export function stockRows<T extends Item>(
    items: Iterable<T>,
    levels: ReadonlyMap<string, bigint>,
    query: string,
    filter: StockFilter,
    barcodeMatches: ReadonlySet<string> = new Set(),
): StockRow<T>[] {
    const q = query.trim().toLowerCase();
    const rows: StockRow<T>[] = [];

    for (const item of items) {
        if (!item.trackStock) {
            continue;
        }

        if (
            q !== '' &&
            !item.name.toLowerCase().includes(q) &&
            !item.sku.toLowerCase().includes(q) &&
            !barcodeMatches.has(item.id)
        ) {
            continue;
        }

        const level = levels.get(item.id);
        const status = stockStatus(level, item.lowStockAt);

        if (filter === 'all' || filter === status) {
            rows.push({ item, level, status });
        }
    }

    return rows.sort((a, b) => a.item.name.localeCompare(b.item.name));
}
