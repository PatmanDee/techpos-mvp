import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';
import { entryText } from './count';

/**
 * CNT-02, ADR 0029 part 4b: one entry of a count, a scan or a typed
 * amount, signed. Written by itself, so it uploads with other entries in
 * one request. The id is the till's own (UUIDv7): uploading again saves
 * nothing twice. The time is the till's, so the item is counted as of
 * when it was counted (CNT-05), however late it syncs.
 */
export type EntryInput = {
    countId: string;
    variantId: string;
    round: number;
    /** Thousandths of a base unit, signed. */
    quantity: bigint;
};

export async function saveCountEntry(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    input: EntryInput,
): Promise<string> {
    const id = uuidv7();

    await db.execute(
        `INSERT INTO stock_count_entries (id, business_id, count_id, variant_id, round, quantity, membership_id, device_id, flag, occurred_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, NULL)`,
        [
            id,
            session.device.business_id,
            input.countId,
            input.variantId,
            input.round,
            entryText(input.quantity),
            membershipId,
            session.device.id,
            new Date().toISOString(),
        ],
    );

    return id;
}
