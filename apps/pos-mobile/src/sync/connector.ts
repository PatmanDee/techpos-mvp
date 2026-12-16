import type {
    CommonPowerSyncDatabase,
    PowerSyncBackendConnector,
    PowerSyncCredentials,
} from '@powersync/react-native';
import { api } from '../api';
import { recordMetric, setSetting } from '../db/database';
import {
    countEntryRun,
    flaggedAdjustments,
    flaggedCountEntries,
    flaggedSales,
    flaggedTicketVersions,
    toUploadItems,
    type QueuedWrite,
} from './upload-items';
import { tokenRefused } from '../leave/leave';
import type { Session } from '../session';
import type { PowerSyncDatabase } from '@powersync/react-native';

/**
 * Connects PowerSync to Laravel (spec 9.2, 9.3, ADR 0012).
 *
 * - Credentials: a 10-minute token from POST /api/v1/sync/token.
 * - Uploads: one local transaction per POST /api/v1/sync/upload, so a sale
 *   always travels with its lines, tenders and change. Stock count entries,
 *   each its own transaction, go up to 100 at a time (ADR 0029 part 4b). A
 *   200 answers the whole batch, flagged items included; anything else is
 *   retried.
 */
type UploadAnswer = {
    acked: string[];
    flagged: { id: string | null; reason: string }[];
};

type TokenAnswer = { token: string; expires_at: string; endpoint: string };

type DeviceAnswer = {
    features?: {
        refund_to_wallet?: unknown;
        till_stock?: unknown;
        till_stock_count?: unknown;
        till_exchange?: unknown;
        till_open_tickets?: unknown;
        till_ticket_merge?: unknown;
        till_customers?: unknown;
        till_wallet?: unknown;
        till_credit?: unknown;
        till_shifts?: unknown;
        till_expenses?: unknown;
    };
    modules?: { inventory?: unknown };
};

/** The device setting that turns refunds to a customer wallet on (ADR 0026). */
export const REFUND_TO_WALLET = 'feature.refund_to_wallet';

/** The Stock tab, behind the Pennant flag TillStock (ADR 0027 part 8). */
export const TILL_STOCK = 'feature.till_stock';

/** Counting on the till, behind the Pennant flag TillStockCount (ADR 0029 part 4b). */
export const TILL_STOCK_COUNT = 'feature.till_stock_count';

/** Exchanges on the till, behind the Pennant flag TillExchange (ADR 0026 part 9). */
export const TILL_EXCHANGE = 'feature.till_exchange';

/** Open tickets on the till, behind the Pennant flag TillOpenTickets (ADR 0030). */
export const TILL_OPEN_TICKETS = 'feature.till_open_tickets';

/** Merging and splitting tickets, behind the Pennant flag TillTicketMerge (ADR 0030 part 6b). */
export const TILL_TICKET_MERGE = 'feature.till_ticket_merge';

/** Customers on the till, behind the Pennant flag TillCustomers (ADR 0031). */
export const TILL_CUSTOMERS = 'feature.till_customers';

/** The device setting that turns store credit on the till on (ADR 0032, ADR 0025 slice 15). */
export const TILL_WALLET = 'feature.till_wallet';

/** The device setting that turns the credit book on the till on (ADR 0033, ADR 0025 slice 16). */
export const TILL_CREDIT = 'feature.till_credit';

/** Shifts and the cash-up on the till, behind the Pennant flag TillShifts (ADR 0034, ADR 0025 slice 17). */
export const TILL_SHIFTS = 'feature.till_shifts';

/** Expenses paid from the till, behind the Pennant flag TillExpenses (ADR 0035, ADR 0025 slice 18). */
export const TILL_EXPENSES = 'feature.till_expenses';

/** Entries sent in one request at most. */
const ENTRY_BATCH = 100;

/** Stock levels and the POS-09 check need the Inventory module. */
export const INVENTORY = 'module.inventory';

export class ZimOrbitConnector implements PowerSyncBackendConnector {
    constructor(
        private readonly session: Session,
        private readonly db: PowerSyncDatabase,
        /** The server no longer knows this till's token (DEV-02). */
        private readonly onRefused: () => void = () => undefined,
    ) {}

    private async call<T>(
        path: string,
        options: { method?: 'GET' | 'POST'; body?: unknown } = {},
    ): Promise<T> {
        try {
            return await api<T>(this.session.apiUrl, path, {
                ...options,
                token: this.session.token,
            });
        } catch (error) {
            if (tokenRefused(error)) {
                this.onRefused();
            }

            throw error;
        }
    }

    async fetchCredentials(): Promise<PowerSyncCredentials> {
        const answer = await this.call<TokenAnswer>('/api/v1/sync/token', {
            method: 'POST',
        });

        void this.refreshFeatures();

        return {
            endpoint: answer.endpoint,
            token: answer.token,
            expiresAt: new Date(answer.expires_at),
        };
    }

    /**
     * Pennant flags the till follows (GET /api/v1/device), stored on the
     * phone so they hold offline. Off until the server says otherwise; a
     * failed call keeps what was stored.
     */
    async refreshFeatures(): Promise<void> {
        try {
            const answer = await this.call<DeviceAnswer>('/api/v1/device');

            await setSetting(
                this.db,
                REFUND_TO_WALLET,
                answer.features?.refund_to_wallet === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_STOCK,
                answer.features?.till_stock === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_STOCK_COUNT,
                answer.features?.till_stock_count === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_EXCHANGE,
                answer.features?.till_exchange === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_OPEN_TICKETS,
                answer.features?.till_open_tickets === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_TICKET_MERGE,
                answer.features?.till_ticket_merge === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_CUSTOMERS,
                answer.features?.till_customers === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_WALLET,
                answer.features?.till_wallet === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_CREDIT,
                answer.features?.till_credit === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_SHIFTS,
                answer.features?.till_shifts === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                TILL_EXPENSES,
                answer.features?.till_expenses === true ? '1' : '0',
            );
            await setSetting(
                this.db,
                INVENTORY,
                answer.modules?.inventory === true ? '1' : '0',
            );
        } catch {
            // Offline or refused: keep the stored value.
        }
    }

    async uploadData(database: CommonPowerSyncDatabase): Promise<void> {
        const peek = await database.getCrudBatch(ENTRY_BATCH);
        const run = peek === null ? 0 : countEntryRun(peek.crud);

        if (run > 0) {
            // The same front of the queue, cut before anything that is not an entry.
            const batch =
                run === peek?.crud.length
                    ? peek
                    : await database.getCrudBatch(run);

            if (batch !== null) {
                await this.send(batch.crud, () => batch.complete());
            }

            return;
        }

        const transaction = await database.getNextCrudTransaction();

        if (transaction === null) {
            return;
        }

        await this.send(transaction.crud, () => transaction.complete());
    }

    /** One POST /api/v1/sync/upload, then the flags it brought back. */
    private async send(
        crud: QueuedWrite[],
        complete: () => Promise<void>,
    ): Promise<void> {
        const items = toUploadItems(crud);
        const body = { items };
        const started = Date.now();

        const answer = await this.call<UploadAnswer>('/api/v1/sync/upload', {
            method: 'POST',
            body,
        });

        // A flagged sale is kept as it was made (ADR 0006); the till shows
        // "Needs attention" until someone opens the sync screen.
        const flags = flaggedSales(crud, answer.flagged);
        const adjustmentFlags = flaggedAdjustments(crud, answer.flagged);
        const entryFlags = flaggedCountEntries(crud, answer.flagged);
        const ticketFlags = flaggedTicketVersions(crud, answer.flagged);

        await complete();

        for (const flag of flags) {
            await this.db.execute(
                'INSERT OR REPLACE INTO sync_flags (id, sale_id, kind, reason, created_at, seen_at) VALUES (?, ?, NULL, ?, ?, NULL)',
                [
                    `${flag.saleId}:${flag.reason}`,
                    flag.saleId,
                    flag.reason,
                    new Date().toISOString(),
                ],
            );
        }

        // ADR 0027 part 8: a flagged adjustment is kept as made, too.
        for (const flag of adjustmentFlags) {
            await this.db.execute(
                "INSERT OR REPLACE INTO sync_flags (id, sale_id, kind, reason, created_at, seen_at) VALUES (?, ?, 'adjustment', ?, ?, NULL)",
                [
                    `${flag.adjustmentId}:${flag.reason}`,
                    flag.adjustmentId,
                    flag.reason,
                    new Date().toISOString(),
                ],
            );
        }

        // ADR 0029 part 4b: an entry that did not count is kept, flagged.
        for (const flag of entryFlags) {
            await this.db.execute(
                "INSERT OR REPLACE INTO sync_flags (id, sale_id, kind, reason, created_at, seen_at) VALUES (?, ?, 'count', ?, ?, NULL)",
                [
                    `${flag.entryId}:${flag.reason}`,
                    flag.entryId,
                    flag.reason,
                    new Date().toISOString(),
                ],
            );
        }

        // ADR 0030: a flagged ticket version is kept as made.
        for (const flag of ticketFlags) {
            await this.db.execute(
                "INSERT OR REPLACE INTO sync_flags (id, sale_id, kind, reason, created_at, seen_at) VALUES (?, ?, 'ticket', ?, ?, NULL)",
                [
                    `${flag.versionId}:${flag.reason}`,
                    flag.versionId,
                    flag.reason,
                    new Date().toISOString(),
                ],
            );
        }

        await recordMetric(this.db, 'upload_ms', Date.now() - started, {
            items: items.length,
            bytes: JSON.stringify(body).length,
            acked: answer.acked.length,
            flagged: answer.flagged,
        });
    }
}
