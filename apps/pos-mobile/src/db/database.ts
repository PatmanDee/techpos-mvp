import {
    PowerSyncDatabase,
    type PowerSyncLogger,
} from '@powersync/react-native';
import { databaseKey } from '../session';
import { AppSchema } from './schema';

/**
 * The one local database, encrypted with SQLCipher. Its key lives in the
 * Android Keystore (ADR 0005), so a copied database file is unreadable.
 */
let database: PowerSyncDatabase | null = null;

/**
 * ADR 0025 section 5: a failed connection is expected offline, so PowerSync
 * logs at debug level and never as a red error. The till shows the calm
 * sync pill instead.
 */
const quietLogger: PowerSyncLogger = {
    log: (record) => {
        if (__DEV__) {
            console.debug(
                `[PowerSync] ${record.message}`,
                record.error instanceof Error
                    ? record.error.message
                    : (JSON.stringify(record.error) ?? ''),
            );
        }
    },
};

export async function openDatabase(): Promise<PowerSyncDatabase> {
    if (database !== null) {
        return database;
    }

    const db = new PowerSyncDatabase({
        schema: AppSchema,
        logger: quietLogger,
        database: {
            dbFilename: 'zimorbit.db',
            sqliteOptions: { encryptionKey: await databaseKey() },
        },
    });

    await db.init();
    database = db;

    return db;
}

/** A local-only setting, e.g. shop rates. */
export async function getSetting(
    db: PowerSyncDatabase,
    key: string,
): Promise<string | null> {
    const row = await db.getOptional<{ value: string | null }>(
        'SELECT value FROM device_settings WHERE id = ?',
        [key],
    );

    return row?.value ?? null;
}

export async function setSetting(
    db: PowerSyncDatabase,
    key: string,
    value: string,
): Promise<void> {
    await db.execute(
        'INSERT OR REPLACE INTO device_settings (id, value) VALUES (?, ?)',
        [key, value],
    );
}

/** Records a measurement for the spike's report (ADR 0013). */
export async function recordMetric(
    db: PowerSyncDatabase,
    kind: string,
    value: number,
    detail: Record<string, unknown> = {},
): Promise<void> {
    const id = `${Date.now()}-${Math.random().toString(16).slice(2)}`;

    await db.execute(
        'INSERT INTO spike_metrics (id, kind, value, detail, created_at) VALUES (?, ?, ?, ?, ?)',
        [id, kind, value, JSON.stringify(detail), new Date().toISOString()],
    );
}
