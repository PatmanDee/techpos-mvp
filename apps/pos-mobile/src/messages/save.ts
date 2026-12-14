import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';
import { messageLogInsert, type LoggedMessage } from './messages';

/**
 * NOT-05 (ADR 0032 part 9): logs a message the till handed to WhatsApp,
 * for the business's usage count. Upload only. The row is built by
 * messageLogInsert, which is tested on Node.
 */
export async function logMessage(
    db: PowerSyncDatabase,
    session: Session,
    message: LoggedMessage,
): Promise<void> {
    const insert = messageLogInsert(session.device.business_id, message, {
        id: uuidv7(),
        at: new Date().toISOString(),
    });

    await db.execute(insert.sql, insert.params);
}
