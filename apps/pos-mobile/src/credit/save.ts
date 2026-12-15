import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';
import { accountPaymentInsert } from './payment';

/**
 * CRD-03, ADR 0034 slice 4c: saves a payment on account taken at the till,
 * in one transaction, with a UUIDv7 made on the phone so a retried upload
 * is the same row (ADR 0006). The shift is the till's open one, if any.
 */
export async function saveAccountPayment(
    db: PowerSyncDatabase,
    session: Session,
    payment: Omit<Parameters<typeof accountPaymentInsert>[1], 'id' | 'at'>,
): Promise<void> {
    const { sql, params } = accountPaymentInsert(session.device, {
        ...payment,
        id: uuidv7(),
        at: new Date().toISOString(),
    });

    await db.writeTransaction(async (tx) => {
        await tx.execute(sql, params);
    });
}
