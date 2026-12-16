import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useState } from 'react';
import { api } from '../api';
import { clearThumbnails } from '../catalogue/thumbnails';
import { t } from '../i18n';
import { forgetSession, saveMark, type Session } from '../session';
import { OPEN_SHIFT } from '../shifts/sql';
import { ZimOrbitConnector } from '../sync/connector';
import type { LeaveSteps } from './leave';

/**
 * Everything the till knows about its business goes: the synced tables,
 * the upload queue, the phone's own settings (features, receipt counter),
 * the tile pictures and the token. The server address stays. Marked first,
 * so an interrupted clear is finished at the next start.
 */
export async function wipeTill(db: PowerSyncDatabase): Promise<void> {
    await saveMark('clearing');
    await db.disconnectAndClear({ clearLocal: true });
    await clearThumbnails();
    await forgetSession();
    await saveMark(null);
}

export async function unsentCount(db: PowerSyncDatabase): Promise<number> {
    return (await db.getUploadQueueStats()).count;
}

/** The real steps behind leave.ts, for this till. */
export function leaveSteps(
    db: PowerSyncDatabase,
    session: Session,
    approval: { membershipId: string; pin: string } | null = null,
): LeaveSteps {
    return {
        facts: async () => ({
            waiting: await unsentCount(db),
            shiftOpen:
                (await db.getOptional(OPEN_SHIFT, [session.device.id])) !==
                null,
        }),
        mark: saveMark,
        ask: async () => {
            await api(session.apiUrl, '/api/v1/device', {
                token: session.token,
            });
        },
        deactivate: async () => {
            if (approval === null) {
                throw new Error('Signing out needs a PIN.');
            }

            await api(
                session.apiUrl,
                `/api/v1/devices/${session.device.id}/deactivate`,
                {
                    method: 'POST',
                    token: session.token,
                    body: {
                        membership_id: approval.membershipId,
                        pin: approval.pin,
                    },
                },
            );
        },
        wipe: () => wipeTill(db),
    };
}

/**
 * Sends the whole upload queue with a recovery token (DEV-02, ADR 0006).
 * PowerSync itself is disconnected while a till is retired.
 */
export async function sendUnsent(
    db: PowerSyncDatabase,
    session: Session,
    recoveryToken: string,
): Promise<void> {
    const connector = new ZimOrbitConnector(
        { ...session, token: recoveryToken },
        db,
    );
    let left = await unsentCount(db);

    while (left > 0) {
        await connector.uploadData(db);
        const now = await unsentCount(db);

        if (now >= left) {
            throw new Error(t('retired.stuck'));
        }

        left = now;
    }
}

/** How many records wait to upload, sales or not; null until counted. */
export function useUnsent(db: PowerSyncDatabase): number | null {
    const [count, setCount] = useState<number | null>(null);

    useEffect(() => {
        let live = true;
        const read = (): void => {
            void unsentCount(db).then(
                (n) => {
                    if (live) {
                        setCount(n);
                    }
                },
                () => undefined,
            );
        };
        read();
        const timer = setInterval(read, 2_000);

        return () => {
            live = false;
            clearInterval(timer);
        };
    }, [db]);

    return count;
}
