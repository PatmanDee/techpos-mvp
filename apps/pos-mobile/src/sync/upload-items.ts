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
 * The rows a transaction is about: a sale, a refund (RET-02), a void
 * (RET-06), a stock adjustment (ADR 0027 part 8), an open ticket and its
 * version (ADR 0030), a customer (ADR 0031), a shift, count or cash
 * event, or a payment on account (ADR 0034), with the column that holds the time it was made.
 */
const HEADS = new Map([
    ['sales', 'device_created_at'],
    ['refunds', 'device_created_at'],
    ['sale_voids', 'device_created_at'],
    ['stock_adjustments', 'occurred_at'],
    ['open_tickets', 'device_created_at'],
    ['open_ticket_versions', 'occurred_at'],
    // ADR 0031: a customer added at the till, with their consents.
    ['customers', 'device_created_at'],
    // ADR 0034: a shift with its opening count, a count with its lines, a cash event.
    ['shifts', 'device_created_at'],
    ['shift_counts', 'device_created_at'],
    ['cash_events', 'device_created_at'],
    // CRD-03, ADR 0034: a payment on account taken on the till.
    ['account_payments', 'occurred_at'],
]);

/**
 * Rows that carry their own time and travel in batches, one row per
 * transaction: a till's stock count entries (ADR 0029 part 4b) and the
 * messages it handed to WhatsApp (ADR 0032 part 9).
 */
const OWN_TIME = new Map([
    ['stock_count_entries', 'occurred_at'],
    // NOT-05: a message the till handed to WhatsApp (ADR 0032 part 9).
    ['business_messages', 'occurred_at'],
]);

/**
 * Every item of one transaction carries its sale's, refund's or void's own
 * device time, so the server records when it happened, not when it
 * arrived (ADR 0006).
 */
export function toUploadItems(crud: readonly QueuedWrite[]): UploadItem[] {
    let headTime: string | undefined;

    for (const entry of crud) {
        const column = HEADS.get(entry.table);
        const value = column === undefined ? undefined : entry.opData?.[column];

        if (typeof value === 'string') {
            headTime = value;
            break;
        }
    }

    const deviceTs = headTime ?? new Date().toISOString();

    return crud.map((entry) => {
        const own = OWN_TIME.get(entry.table);
        const ownTime = own === undefined ? undefined : entry.opData?.[own];

        return {
            op: entry.op,
            table: entry.table,
            id: entry.id,
            data: serverTypes(entry.table, entry.opData ?? {}),
            // Stable across retries of the same entry, unique per entry.
            idempotency_key: `${entry.table}:${entry.id}:${entry.op}:${entry.clientId}`,
            device_ts: typeof ownTime === 'string' ? ownTime : deviceTs,
        };
    });
}

/**
 * How many writes at the front of the upload queue are stock count
 * entries (ADR 0029 part 4b) or message log rows (ADR 0032 part 9), which
 * carry their own time. Each is its own transaction, so they go up
 * together in one request instead of one request per scan; anything else
 * waits for its own transaction.
 */
export function countEntryRun(
    crud: readonly Pick<QueuedWrite, 'table'>[],
): number {
    const end = crud.findIndex((entry) => !OWN_TIME.has(entry.table));

    return end === -1 ? crud.length : end;
}

/**
 * ADR 0029 part 4b: the count entries behind the server's flags (late,
 * cancelled, old_round and the others), and refusals such as an unknown
 * count. Flags without an id are not an entry's.
 */
export function flaggedCountEntries(
    crud: readonly QueuedWrite[],
    flagged: readonly { id: string | null; reason: string }[],
): { entryId: string; reason: string }[] {
    const entries = new Set(
        crud.filter((e) => e.table === 'stock_count_entries').map((e) => e.id),
    );

    return flagged.flatMap(({ id, reason }) =>
        id !== null && entries.has(id) ? [{ entryId: id, reason }] : [],
    );
}

/**
 * ADR 0030: the ticket versions behind the server's flags (ticket_closed,
 * ticket_two_tills, ticket_approval_missing) and refusals. A paid version's
 * flag belongs to its sale, which flaggedSales finds.
 */
export function flaggedTicketVersions(
    crud: readonly QueuedWrite[],
    flagged: readonly { id: string | null; reason: string }[],
): { versionId: string; reason: string }[] {
    const versions = new Set(
        crud
            .filter(
                (e) =>
                    e.table === 'open_ticket_versions' &&
                    typeof e.opData?.sale_id !== 'string',
            )
            .map((e) => e.id),
    );

    return flagged.flatMap(({ id, reason }) =>
        id !== null && versions.has(id) ? [{ versionId: id, reason }] : [],
    );
}

/**
 * SQLite keeps booleans as 1 or 0 and JSON as text; the API wants JSON
 * true or false, and a ticket's cart as JSON (ADR 0030).
 */
function serverTypes(
    table: string,
    data: Record<string, unknown>,
): Record<string, unknown> {
    if (table === 'open_ticket_versions' && 'cart' in data) {
        return {
            ...data,
            cart: typeof data.cart === 'string' ? JSON.parse(data.cart) : null,
        };
    }

    // ADR 0034: the till's expected cash, kept as JSON text on the phone.
    if (table === 'shift_counts' && 'expected' in data) {
        return {
            ...data,
            expected:
                typeof data.expected === 'string'
                    ? JSON.parse(data.expected)
                    : null,
        };
    }

    if (table === 'shift_count_lines' && 'loose' in data) {
        return { ...data, loose: data.loose === 1 || data.loose === true };
    }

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

    if (table === 'customer_consents' && 'granted' in data) {
        return {
            ...data,
            granted: data.granted === 1 || data.granted === true,
        };
    }

    if (table === 'refund_lines' && 'restock' in data) {
        return {
            ...data,
            restock: data.restock === 1 || data.restock === true,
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
 * A refund's or void's flags, and its rows', belong to the original sale,
 * whose receipt shows them (ADR 0026). Flags without an id (a refused
 * batch) belong to the transaction's sale.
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

            if (HEADS.has(entry.table)) {
                firstSale ??= entry.opData.sale_id;
            }
        }
    }

    // A refund's lines and payouts name the refund, not the sale. An
    // exchange tender names a refund too, but belongs to its own sale.
    for (const entry of crud) {
        const refundId = entry.opData?.refund_id;

        if (
            entry.table !== 'sale_tenders' &&
            typeof refundId === 'string' &&
            saleOf.has(refundId)
        ) {
            saleOf.set(entry.id, saleOf.get(refundId) as string);
        }
    }

    // ADR 0030: a ticket version that names no sale has its own flags.
    const ticketOnly = new Set(
        crud
            .filter(
                (e) =>
                    e.table === 'open_ticket_versions' &&
                    typeof e.opData?.sale_id !== 'string',
            )
            .map((e) => e.id),
    );

    return flagged.flatMap(({ id, reason }) => {
        if (id !== null && ticketOnly.has(id)) {
            return [];
        }

        const saleId = (id === null ? null : saleOf.get(id)) ?? firstSale;

        return saleId === null ? [] : [{ saleId, reason }];
    });
}

/**
 * ADR 0027 part 8: the adjustments behind the server's flags, on the
 * adjustment or one of its lines. Flags without an id belong to the
 * transaction's adjustment.
 */
export function flaggedAdjustments(
    crud: readonly QueuedWrite[],
    flagged: readonly { id: string | null; reason: string }[],
): { adjustmentId: string; reason: string }[] {
    const adjustmentOf = new Map<string, string>();
    let first: string | null = null;

    for (const entry of crud) {
        if (entry.table === 'stock_adjustments') {
            adjustmentOf.set(entry.id, entry.id);
            first ??= entry.id;
        } else if (
            entry.table === 'stock_adjustment_lines' &&
            typeof entry.opData?.adjustment_id === 'string'
        ) {
            adjustmentOf.set(entry.id, entry.opData.adjustment_id);
        }
    }

    if (first === null) {
        return [];
    }

    return flagged.flatMap(({ id, reason }) => {
        const adjustmentId = id === null ? first : adjustmentOf.get(id);

        return adjustmentId === undefined || adjustmentId === null
            ? []
            : [{ adjustmentId, reason }];
    });
}
