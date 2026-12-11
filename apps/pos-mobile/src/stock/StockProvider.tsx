import { createContext, useContext, useMemo, type ReactNode } from 'react';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { INVENTORY, TILL_STOCK } from '../sync/connector';
import { useSync } from '../sync/SyncProvider';
import { tillLevels, type PendingRow } from './levels';
import { negativeStockMode, type NegativeStockMode } from './shortages';

/**
 * Stock on the till (ADR 0027 part 8): this shop's synced levels less this
 * till's waiting uploads, the items that keep stock, the owner's POS-09
 * setting, and whether the Stock tab is on. Everything comes from the
 * local database, so it works offline.
 */
export type StockItem = {
    id: string;
    name: string;
    sku: string;
    unit: string;
    trackStock: boolean;
    lowStockAt: string | null;
};

type StockValue = {
    /** Thousandths of a base unit, by variant id; missing means never stocked here. */
    levels: ReadonlyMap<string, bigint>;
    items: ReadonlyMap<string, StockItem>;
    /** Base units per pack, by pack id, for selling by the pack. */
    packFactors: ReadonlyMap<string, string>;
    mode: NegativeStockMode;
    /** The business has the Inventory module (levels and the POS-09 check). */
    inventory: boolean;
    /** The Stock tab is on (the Pennant flag TillStock, with the module). */
    tabOn: boolean;
    /** Levels are there to go by: the module, and a finished first sync. */
    ready: boolean;
    lastSyncedAt: Date | null;
    /** Rows this till has not uploaded yet that move stock. */
    waiting: number;
};

const StockContext = createContext<StockValue | null>(null);

/*
 * This till's rows the server has not stored yet: a sale or a void has no
 * server_received_at until it comes back, an adjustment no created_at.
 */
const PENDING = `
SELECT 'sale' AS kind, l.item_id AS variant_id, l.quantity, l.pack_factor
  FROM sale_lines l JOIN sales s ON s.id = l.sale_id
 WHERE s.device_id = ? AND s.server_received_at IS NULL AND l.item_id IS NOT NULL
UNION ALL
SELECT 'refund', l.item_id, l.quantity, l.pack_factor
  FROM refund_lines l JOIN refunds r ON r.id = l.refund_id
 WHERE r.device_id = ? AND r.server_received_at IS NULL AND l.restock = 1 AND l.item_id IS NOT NULL
UNION ALL
SELECT 'void', l.item_id, l.quantity, l.pack_factor
  FROM sale_voids v JOIN sale_lines l ON l.sale_id = v.sale_id
 WHERE v.device_id = ? AND v.server_received_at IS NULL AND l.item_id IS NOT NULL
UNION ALL
SELECT 'adjustment', l.variant_id, l.quantity, NULL
  FROM stock_adjustment_lines l JOIN stock_adjustments a ON a.id = l.adjustment_id
 WHERE a.device_id = ? AND a.created_at IS NULL`;

export function StockProvider({ children }: { children: ReactNode }) {
    const { db, session } = useApp();
    const { hasSynced, lastSyncedAt } = useSync();
    const deviceId = session?.device.id ?? '';
    const storeId = session?.device.store_id ?? '';

    const settings = useRows<{ id: string; value: string | null }>(
        db,
        'SELECT id, value FROM device_settings WHERE id IN (?, ?)',
        [TILL_STOCK, INVENTORY],
    );
    const [business] = useRows<{ negative_stock: string | null }>(
        db,
        'SELECT negative_stock FROM businesses LIMIT 1',
    );
    const synced = useRows<{ variant_id: string; quantity: string }>(
        db,
        'SELECT variant_id, quantity FROM stock_levels WHERE store_id = ?',
        [storeId],
        500,
    );
    const pending = useRows<PendingRow>(db, PENDING, [
        deviceId,
        deviceId,
        deviceId,
        deviceId,
    ]);
    const variants = useRows<{
        id: string;
        product_name: string;
        variant_name: string | null;
        sku: string;
        unit: string;
        track_stock: number | null;
        low_stock_at: string | null;
    }>(
        db,
        `SELECT v.id, p.name AS product_name, v.name AS variant_name, v.sku, v.unit, v.track_stock, v.low_stock_at
           FROM product_variants v JOIN products p ON p.id = v.product_id`,
        [],
        500,
    );

    const packs = useRows<{ id: string; factor: string }>(
        db,
        'SELECT id, factor FROM variant_packs',
    );

    const value = useMemo((): StockValue => {
        const on = (key: string): boolean =>
            settings.find((s) => s.id === key)?.value === '1';
        const inventory = on(INVENTORY);
        let levels: Map<string, bigint>;

        try {
            levels = tillLevels(synced, pending);
        } catch {
            levels = new Map();
        }

        return {
            levels,
            items: new Map(
                variants.map((v) => [
                    v.id,
                    {
                        id: v.id,
                        name:
                            v.variant_name === null || v.variant_name === ''
                                ? v.product_name
                                : `${v.product_name} ${v.variant_name}`,
                        sku: v.sku,
                        unit: v.unit,
                        // A row synced before track_stock existed keeps stock.
                        trackStock: v.track_stock !== 0,
                        lowStockAt: v.low_stock_at,
                    },
                ]),
            ),
            packFactors: new Map(packs.map((p) => [p.id, p.factor])),
            mode: negativeStockMode(business?.negative_stock),
            inventory,
            tabOn: inventory && on(TILL_STOCK),
            ready: inventory && hasSynced,
            lastSyncedAt,
            waiting: pending.length,
        };
    }, [
        settings,
        business,
        synced,
        pending,
        variants,
        packs,
        hasSynced,
        lastSyncedAt,
    ]);

    return (
        <StockContext.Provider value={value}>{children}</StockContext.Provider>
    );
}

export function useStock(): StockValue {
    const value = useContext(StockContext);

    if (value === null) {
        throw new Error('useStock needs a StockProvider.');
    }

    return value;
}
