import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import type { Session } from '../session';
import {
    cashEventWrites,
    countWrites,
    openShiftWrites,
    type CashEventKind,
    type CountKind,
    type CountLineRow,
    type Statement,
} from './sql';

/**
 * SHF-01 to SHF-05, ADR 0034: the till's shift writes, each in one
 * transaction so a count never goes up without its lines. Ids are UUIDv7
 * made on the phone, so a retried upload is the same rows (ADR 0006).
 */
async function write(
    db: PowerSyncDatabase,
    statements: Statement[],
): Promise<void> {
    await db.writeTransaction(async (tx) => {
        for (const { sql, params } of statements) {
            await tx.execute(sql, params);
        }
    });
}

export async function openShift(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    lines: readonly CountLineRow[],
): Promise<string> {
    const shiftId = uuidv7();

    await write(
        db,
        openShiftWrites(session.device, {
            shiftId,
            countId: uuidv7(),
            membershipId,
            at: new Date().toISOString(),
            lines,
            lineIds: lines.map(() => uuidv7()),
        }),
    );

    return shiftId;
}

export async function saveCount(
    db: PowerSyncDatabase,
    session: Session,
    count: {
        shiftId: string;
        kind: Exclude<CountKind, 'open'>;
        membershipId: string;
        approvedBy: string | null;
        reason: string | null;
        expected: Record<string, number> | null;
        lines: readonly CountLineRow[];
    },
): Promise<void> {
    await write(
        db,
        countWrites(session.device, {
            ...count,
            countId: uuidv7(),
            at: new Date().toISOString(),
            lineIds: count.lines.map(() => uuidv7()),
        }),
    );
}

export async function saveCashEvent(
    db: PowerSyncDatabase,
    session: Session,
    event: {
        shiftId: string | null;
        kind: CashEventKind;
        currency: string | null;
        amountMinor: number | null;
        reason: string | null;
        note: string | null;
        membershipId: string;
        approvedBy: string | null;
    },
): Promise<void> {
    await write(
        db,
        cashEventWrites(session.device, {
            ...event,
            id: uuidv7(),
            at: new Date().toISOString(),
        }),
    );
}
