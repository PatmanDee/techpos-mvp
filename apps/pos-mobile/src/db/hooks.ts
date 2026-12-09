import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useState } from 'react';

/**
 * Rows of a query, kept up to date as PowerSync downloads or the till
 * writes. Throttled so a big catalogue download does not redraw the screen
 * on every row.
 */
export function useRows<T>(
    db: PowerSyncDatabase,
    sql: string,
    params: readonly unknown[] = [],
    throttleMs = 250,
): T[] {
    const [rows, setRows] = useState<T[]>([]);
    const key = JSON.stringify(params);

    useEffect(() => {
        const abort = new AbortController();

        db.watch(
            sql,
            [...params],
            {
                onResult: (result) =>
                    setRows((result.rows?._array ?? []) as T[]),
                onError: () => setRows([]),
            },
            { signal: abort.signal, throttleMs },
        );

        return () => abort.abort();
        // params are compared by value through key.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [db, sql, key, throttleMs]);

    return rows;
}
