import type {
    CommonPowerSyncDatabase,
    PowerSyncBackendConnector,
    PowerSyncCredentials,
} from '@powersync/react-native';
import { api } from '../api';
import { recordMetric, setSetting } from '../db/database';
import {
    flaggedAdjustments,
    flaggedSales,
    toUploadItems,
} from './upload-items';
import type { Session } from '../session';
import type { PowerSyncDatabase } from '@powersync/react-native';

/**
 * Connects PowerSync to Laravel (spec 9.2, 9.3, ADR 0012).
 *
 * - Credentials: a 10-minute token from POST /api/v1/sync/token.
 * - Uploads: one local transaction per POST /api/v1/sync/upload, so a sale
 *   always travels with its lines, tenders and change. A 200 answers the
 *   whole batch, flagged items included; anything else is retried.
 */
type UploadAnswer = {
    acked: string[];
    flagged: { id: string | null; reason: string }[];
};

type TokenAnswer = { token: string; expires_at: string; endpoint: string };

type DeviceAnswer = {
    features?: { refund_to_wallet?: unknown; till_stock?: unknown };
    modules?: { inventory?: unknown };
};

/** The device setting that turns refunds to a customer wallet on (ADR 0026). */
export const REFUND_TO_WALLET = 'feature.refund_to_wallet';

/** The Stock tab, behind the Pennant flag TillStock (ADR 0027 part 8). */
export const TILL_STOCK = 'feature.till_stock';

/** Stock levels and the POS-09 check need the Inventory module. */
export const INVENTORY = 'module.inventory';

export class ZimOrbitConnector implements PowerSyncBackendConnector {
    constructor(
        private readonly session: Session,
        private readonly db: PowerSyncDatabase,
    ) {}

    async fetchCredentials(): Promise<PowerSyncCredentials> {
        const answer = await api<TokenAnswer>(
            this.session.apiUrl,
            '/api/v1/sync/token',
            { method: 'POST', token: this.session.token },
        );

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
    private async refreshFeatures(): Promise<void> {
        try {
            const answer = await api<DeviceAnswer>(
                this.session.apiUrl,
                '/api/v1/device',
                { token: this.session.token },
            );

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
                INVENTORY,
                answer.modules?.inventory === true ? '1' : '0',
            );
        } catch {
            // Offline or refused: keep the stored value.
        }
    }

    async uploadData(database: CommonPowerSyncDatabase): Promise<void> {
        const transaction = await database.getNextCrudTransaction();

        if (transaction === null) {
            return;
        }

        const items = toUploadItems(transaction.crud);
        const body = { items };
        const started = Date.now();

        const answer = await api<UploadAnswer>(
            this.session.apiUrl,
            '/api/v1/sync/upload',
            { method: 'POST', token: this.session.token, body },
        );

        // A flagged sale is kept as it was made (ADR 0006); the till shows
        // "Needs attention" until someone opens the sync screen.
        const flags = flaggedSales(transaction.crud, answer.flagged);
        const adjustmentFlags = flaggedAdjustments(
            transaction.crud,
            answer.flagged,
        );

        await transaction.complete();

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

        await recordMetric(this.db, 'upload_ms', Date.now() - started, {
            items: items.length,
            bytes: JSON.stringify(body).length,
            acked: answer.acked.length,
            flagged: answer.flagged,
        });
    }
}
