import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';
import { signedQuantity, type Direction, type Reason } from './adjust';

/**
 * INV-03, ADR 0027 part 8: a till's adjustment of one item, written with
 * its line in one local transaction so it uploads as one batch. The ids are
 * the till's own (UUIDv7): uploading again saves nothing twice. The server
 * writes the stock movement; the till never writes a ledger row.
 */
export type AdjustmentInput = {
    variantId: string;
    direction: Direction;
    reason: Reason;
    /** Above zero, in base units, as exact text. */
    quantity: string;
    note: string | null;
    /** Who approved it with their PIN, when the person lacks stock.adjust. */
    approvedBy: string | null;
};

export async function saveAdjustment(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    input: AdjustmentInput,
): Promise<string> {
    const id = uuidv7();
    const {
        business_id: businessId,
        store_id: storeId,
        id: deviceId,
    } = session.device;
    const at = new Date().toISOString();

    await db.writeTransaction(async (tx) => {
        await tx.execute(
            `INSERT INTO stock_adjustments (id, business_id, store_id, device_id, membership_id, approved_by_membership_id, reason, note, occurred_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)`,
            [
                id,
                businessId,
                storeId,
                deviceId,
                membershipId,
                input.approvedBy,
                input.reason,
                input.note,
                at,
            ],
        );
        await tx.execute(
            `INSERT INTO stock_adjustment_lines (id, business_id, adjustment_id, position, variant_id, quantity, counted_quantity, created_at)
             VALUES (?, ?, ?, 1, ?, ?, NULL, NULL)`,
            [
                uuidv7(),
                businessId,
                id,
                input.variantId,
                signedQuantity(input.direction, input.quantity),
            ],
        );
    });

    return id;
}
