import {
    createContext,
    useContext,
    useEffect,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { ZimOrbitConnector } from './connector';
import { syncPill, type SyncFacts, type SyncTone } from './status';

/**
 * Keeps the till connected to PowerSync while it is registered (it retries
 * on its own offline and uploads the queue when the network returns), and
 * works out the calm status pill (ADR 0025 section 5).
 */
type SyncValue = SyncFacts & {
    tone: SyncTone;
    label: string;
    lastUpload: string | null;
    /** When the till last finished a download: "as of last sync" (ADR 0027). */
    lastSyncedAt: Date | null;
    /** Whether the till has finished its first full download. */
    hasSynced: boolean;
};

const SyncContext = createContext<SyncValue | null>(null);

export function SyncProvider({ children }: { children: ReactNode }) {
    const { db, session } = useApp();
    const [link, setLink] = useState({
        connected: false,
        uploading: false,
        lastSyncedAt: db.currentStatus.lastSyncedAt ?? null,
        hasSynced: db.currentStatus.hasSynced ?? false,
    });
    const deviceId = session?.device.id ?? '';

    useEffect(() => {
        if (session === null) {
            return;
        }

        void db.connect(new ZimOrbitConnector(session, db));

        const dispose = db.registerListener({
            statusChanged: (status) =>
                setLink({
                    connected: status.connected,
                    uploading: status.dataFlowStatus.uploading ?? false,
                    lastSyncedAt: status.lastSyncedAt ?? null,
                    hasSynced: status.hasSynced ?? false,
                }),
        });

        return () => {
            dispose();
            void db.disconnect();
        };
    }, [db, session]);

    const [waiting] = useRows<{ n: number }>(
        db,
        'SELECT count(*) AS n FROM sales WHERE device_id = ? AND server_received_at IS NULL',
        [deviceId],
    );
    const [flagged] = useRows<{ n: number }>(
        db,
        'SELECT count(DISTINCT sale_id) AS n FROM sync_flags WHERE seen_at IS NULL',
    );
    const [upload] = useRows<{ at: string | null }>(
        db,
        "SELECT max(created_at) AS at FROM spike_metrics WHERE kind = 'upload_ms'",
    );

    const value = useMemo(() => {
        const facts: SyncFacts = {
            connected: link.connected,
            uploading: link.uploading,
            salesWaiting: waiting?.n ?? 0,
            flagged: flagged?.n ?? 0,
        };

        return {
            ...facts,
            ...syncPill(facts),
            lastUpload: upload?.at ?? null,
            lastSyncedAt: link.lastSyncedAt,
            hasSynced: link.hasSynced,
        };
    }, [link, waiting, flagged, upload]);

    return (
        <SyncContext.Provider value={value}>{children}</SyncContext.Provider>
    );
}

export function useSync(): SyncValue {
    const value = useContext(SyncContext);

    if (value === null) {
        throw new Error('useSync needs a SyncProvider.');
    }

    return value;
}
