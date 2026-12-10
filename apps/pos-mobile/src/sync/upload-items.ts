import type { CrudEntry } from '@powersync/react-native';

/**
 * What one PowerSync transaction becomes in POST /api/v1/sync/upload
 * (spec 9.3, ADR 0012). No native imports, so it is unit-tested on Node.
 */
export type UploadItem = {
    op: string;
    table: string;
    id: string;
    data: Record<string, unknown>;
    idempotency_key: string;
    device_ts: string;
};

/** The fields of a CrudEntry this mapping reads. */
export type QueuedWrite = Pick<
    CrudEntry,
    'op' | 'table' | 'id' | 'opData' | 'clientId'
>;

/**
 * Every item of one transaction carries the sale's own device time, so the
 * server records when the sale happened, not when it arrived (ADR 0006).
 */
export function toUploadItems(crud: readonly QueuedWrite[]): UploadItem[] {
    const saleTime = crud.find(
        (entry) =>
            entry.table === 'sales' &&
            typeof entry.opData?.device_created_at === 'string',
    )?.opData?.device_created_at as string | undefined;
    const deviceTs = saleTime ?? new Date().toISOString();

    return crud.map((entry) => ({
        op: entry.op,
        table: entry.table,
        id: entry.id,
        data: serverTypes(entry.table, entry.opData ?? {}),
        // Stable across retries of the same entry, unique per entry.
        idempotency_key: `${entry.table}:${entry.id}:${entry.op}:${entry.clientId}`,
        device_ts: deviceTs,
    }));
}

/** SQLite keeps booleans as 1 or 0; the API wants JSON true or false. */
function serverTypes(
    table: string,
    data: Record<string, unknown>,
): Record<string, unknown> {
    if (table === 'sale_lines' && 'price_includes_tax' in data) {
        const value = data.price_includes_tax;

        return {
            ...data,
            price_includes_tax:
                value === null || value === undefined
                    ? null
                    : value === 1 || value === true,
        };
    }

    if (table === 'sales' && 'prices_include_tax' in data) {
        return {
            ...data,
            prices_include_tax:
                data.prices_include_tax === 1 ||
                data.prices_include_tax === true,
        };
    }

    return data;
}

/**
 * The sales behind the server's flags (ADR 0012: `flagged` lists every
 * { id, reason }, for a sale or one of its lines, tenders or change parts).
 * Flags without an id (a refused batch) belong to the transaction's sale.
 */
export function flaggedSales(
    crud: readonly QueuedWrite[],
    flagged: readonly { id: string | null; reason: string }[],
): { saleId: string; reason: string }[] {
    const saleOf = new Map<string, string>();
    let firstSale: string | null = null;

    for (const entry of crud) {
        if (entry.table === 'sales') {
            saleOf.set(entry.id, entry.id);
            firstSale ??= entry.id;
        } else if (typeof entry.opData?.sale_id === 'string') {
            saleOf.set(entry.id, entry.opData.sale_id);
        }
    }

    return flagged.flatMap(({ id, reason }) => {
        const saleId = (id === null ? null : saleOf.get(id)) ?? firstSale;

        return saleId === null ? [] : [{ saleId, reason }];
    });
}
