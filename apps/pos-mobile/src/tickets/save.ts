import type { Money } from '@pos/core';
import type { PowerSyncDatabase } from '@powersync/react-native';
import { getSetting, setSetting } from '../db/database';
import { uuidv7 } from '../ids';
import type { WriteTx } from '../sale';
import type { Session } from '../session';
import { snapshotText, type TicketSnapshot, type VersionKind } from './tickets';

/**
 * Writes open tickets to the local database (TKT-01, TKT-02, ADR 0030).
 * A new ticket and its first version go in one transaction, so they upload
 * together; every later change is one more version. Nothing is ever
 * updated or deleted, so two tills offline never overwrite each other.
 */

/**
 * The next ticket number on this till: one sequence per till, so numbers
 * never clash offline. After a reinstall it continues from the highest
 * number this till's tickets still on the phone carry.
 */
export async function nextTicketNumber(
    db: PowerSyncDatabase,
    session: Session,
): Promise<number> {
    const saved = Number((await getSetting(db, 'ticket_sequence')) ?? '0');
    const synced = await db.getOptional<{ number: number | null }>(
        'SELECT MAX(number) AS number FROM open_tickets WHERE device_id = ?',
        [session.device.id],
    );
    const next = Math.max(saved, synced?.number ?? 0) + 1;

    await setSetting(db, 'ticket_sequence', String(next));

    return next;
}

type VersionFields = {
    ticketId: string;
    kind: VersionKind;
    membershipId: string;
    at: string;
    basedOn?: string | null;
    name?: string | null;
    snapshot?: TicketSnapshot;
    total?: Money;
    saleId?: string;
    reason?: string | null;
    approvedBy?: string | null;
};

async function insertVersion(
    tx: WriteTx,
    session: Session,
    fields: VersionFields,
): Promise<string> {
    const id = uuidv7();

    await tx.execute(
        `INSERT INTO open_ticket_versions (id, business_id, ticket_id, kind, based_on_id, device_id, device_name,
            membership_id, approved_by_membership_id, name, currency, cart, total_minor, sale_id, reason, flag, occurred_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)`,
        [
            id,
            session.device.business_id,
            fields.ticketId,
            fields.kind,
            fields.basedOn ?? null,
            session.device.id,
            session.device.name,
            fields.membershipId,
            fields.approvedBy ?? null,
            fields.name ?? null,
            fields.total?.currency ?? null,
            fields.snapshot === undefined
                ? null
                : snapshotText(fields.snapshot),
            fields.total?.minor ?? null,
            fields.saleId ?? null,
            fields.reason ?? null,
            fields.at,
        ],
    );

    return id;
}

export type SavedTicket = {
    ticketId: string;
    number: number;
    versionId: string;
};

/**
 * Saves the cart as a ticket: a new ticket when `ticket` is null, or a new
 * version of the ticket the cart was opened from, based on the version it
 * was loaded at (so two tills saving the same one are spotted).
 */
export async function saveTicket(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    input: {
        ticket: { id: string; number: number; basedOn: string | null } | null;
        name: string | null;
        snapshot: TicketSnapshot;
        total: Money;
    },
): Promise<SavedTicket> {
    if (input.snapshot.lines.length === 0) {
        throw new Error('A ticket needs a line.');
    }

    const at = new Date().toISOString();
    const ticketId = input.ticket?.id ?? uuidv7();
    const number =
        input.ticket?.number ?? (await nextTicketNumber(db, session));
    const name =
        input.name?.trim() === '' ? null : (input.name?.trim() ?? null);
    let versionId = '';

    await db.writeTransaction(async (tx) => {
        if (input.ticket === null) {
            await tx.execute(
                `INSERT INTO open_tickets (id, business_id, store_id, device_id, number, created_by_membership_id,
                    device_created_at, status, closed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'open', NULL)`,
                [
                    ticketId,
                    session.device.business_id,
                    session.device.store_id,
                    session.device.id,
                    number,
                    membershipId,
                    at,
                ],
            );
        }

        versionId = await insertVersion(tx, session, {
            ticketId,
            kind: 'save',
            membershipId,
            at,
            basedOn: input.ticket?.basedOn ?? null,
            name: name === null ? null : name.slice(0, 60),
            snapshot: input.snapshot,
            total: input.total,
        });
    });

    return { ticketId, number, versionId };
}

/** A till loaded the ticket, so other tills can say "Open on Till 2". */
export async function markOpened(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    ticketId: string,
): Promise<void> {
    await db.writeTransaction((tx) =>
        insertVersion(tx, session, {
            ticketId,
            kind: 'open',
            membershipId,
            at: new Date().toISOString(),
        }).then(() => undefined),
    );
}

/** LPV-01: deleted, with the reason and anyone who approved it. */
export async function deleteTicket(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    ticketId: string,
    reason: string | null,
    approvedBy: string | null,
): Promise<void> {
    await db.writeTransaction((tx) =>
        insertVersion(tx, session, {
            ticketId,
            kind: 'deleted',
            membershipId,
            at: new Date().toISOString(),
            reason:
                reason === null ? null : reason.trim().slice(0, 255) || null,
            approvedBy,
        }).then(() => undefined),
    );
}

/**
 * The version that says a sale paid the ticket, written in the sale's own
 * transaction so the two upload together.
 */
export async function insertPaidVersion(
    tx: WriteTx,
    session: Session,
    membershipId: string,
    ticketId: string,
    saleId: string,
    at: string,
): Promise<void> {
    await insertVersion(tx, session, {
        ticketId,
        kind: 'paid',
        membershipId,
        at,
        saleId,
    });
}
