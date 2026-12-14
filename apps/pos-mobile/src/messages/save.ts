import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';

/**
 * NOT-05 (ADR 0032 part 9): logs a message the till handed to WhatsApp,
 * for the business's usage count. No number and no text. Upload only; the
 * server adds the shop, the device and the status.
 */
export async function logMessage(
    db: PowerSyncDatabase,
    session: Session,
    message: {
        customerId: string;
        kind: 'receipt';
        saleId: string | null;
        membershipId: string | null;
    },
): Promise<void> {
    await db.execute(
        `INSERT INTO business_messages (id, business_id, customer_id, kind, channel, sale_id,
            membership_id, occurred_at)
         VALUES (?, ?, ?, ?, 'wa_link', ?, ?, ?)`,
        [
            uuidv7(),
            session.device.business_id,
            message.customerId,
            message.kind,
            message.saleId,
            message.membershipId,
            new Date().toISOString(),
        ],
    );
}
