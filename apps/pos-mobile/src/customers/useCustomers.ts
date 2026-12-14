import { useMemo } from 'react';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { TILL_CUSTOMERS } from '../sync/connector';
import type { CustomerRow, GroupRow } from './customers';

export type Customers = {
    /** The TillCustomers flag (ADR 0031), from GET /api/v1/device. */
    on: boolean;
    rows: CustomerRow[];
    groups: GroupRow[];
    byId: ReadonlyMap<string, CustomerRow>;
};

/**
 * ADR 0031: the customers and groups this till holds. A small shop has a
 * few hundred or thousand; they are searched in memory (searchCustomers).
 */
export function useCustomers(): Customers {
    const { db } = useApp();
    const flag = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [TILL_CUSTOMERS],
    );
    const rows = useRows<CustomerRow>(
        db,
        `SELECT id, name, phone, tin, vat_number, customer_group_id, price_level_id,
            consents_details, consents_messages, merged_into_id, archived_at
         FROM customers`,
    );
    const groups = useRows<GroupRow>(
        db,
        'SELECT id, price_level_id, archived_at FROM customer_groups',
    );

    return useMemo(
        () => ({
            on: flag[0]?.value === '1',
            rows,
            groups,
            byId: new Map(rows.map((r) => [r.id, r] as const)),
        }),
        [flag, rows, groups],
    );
}

/** Only the TillCustomers flag, for screens that do not need the rows. */
export function useCustomersOn(): boolean {
    const { db } = useApp();
    const flag = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [TILL_CUSTOMERS],
    );

    return flag[0]?.value === '1';
}
