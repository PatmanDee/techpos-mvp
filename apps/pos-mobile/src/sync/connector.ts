import type {
    CommonPowerSyncDatabase,
    PowerSyncBackendConnector,
    PowerSyncCredentials,
} from '@powersync/react-native';
import { api } from '../api';
import { recordMetric } from '../db/database';
import { flaggedSales, toUploadItems } from './upload-items';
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

export class TechposConnector implements PowerSyncBackendConnector {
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

        return {
            endpoint: answer.endpoint,
            token: answer.token,
            expiresAt: new Date(answer.expires_at),
        };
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

        await transaction.complete();

        for (const flag of flags) {
            await this.db.execute(
                'INSERT OR REPLACE INTO sync_flags (id, sale_id, reason, created_at, seen_at) VALUES (?, ?, ?, ?, NULL)',
                [
                    `${flag.saleId}:${flag.reason}`,
                    flag.saleId,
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
