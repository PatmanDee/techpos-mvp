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
    relatedTicketId?: string | null;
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
        `INSERT INTO open_ticket_versions (id, business_id, ticket_id, kind, based_on_id, related_ticket_id, device_id,
            device_name, membership_id, approved_by_membership_id, name, currency, cart, total_minor, sale_id, reason, flag,
            occurred_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)`,
        [
            id,
            session.device.business_id,
            fields.ticketId,
            fields.kind,
            fields.basedOn ?? null,
            fields.relatedTicketId ?? null,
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
 * TKT-02 (ADR 0030 part 6b): a ticket added to the cart, and the version
 * it was added at, which a merge names so a later change on another till
 * is spotted.
 */
export type MergedSource = { id: string; basedOn: string | null };

/**
 * Closes each ticket added to the cart as merged into `intoId`. Written
 * before the save or payment of `intoId`, in the same transaction, so the
 * server sees the merges while that ticket is still open.
 */
export async function insertMergedVersions(
    tx: WriteTx,
    session: Session,
    membershipId: string,
    intoId: string,
    sources: readonly MergedSource[],
    at: string,
): Promise<void> {
    for (const source of sources) {
        await insertVersion(tx, session, {
            ticketId: source.id,
            kind: 'merged',
            membershipId,
            at,
            basedOn: source.basedOn,
            relatedTicketId: intoId,
        });
    }
}

/** A new ticket row, numbered on this till. */
async function insertTicket(
    tx: WriteTx,
    session: Session,
    membershipId: string,
    ticketId: string,
    number: number,
    at: string,
): Promise<void> {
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

function cleanName(name: string | null): string | null {
    const trimmed = name?.trim() ?? '';

    return trimmed === '' ? null : trimmed.slice(0, 60);
}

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
        /** TKT-02: tickets added to the cart, closed as merged into this one. */
        merged?: readonly MergedSource[];
    },
): Promise<SavedTicket> {
    if (input.snapshot.lines.length === 0) {
        throw new Error('A ticket needs a line.');
    }

    const at = new Date().toISOString();
    const ticketId = input.ticket?.id ?? uuidv7();
    const number =
        input.ticket?.number ?? (await nextTicketNumber(db, session));
    let versionId = '';

    await db.writeTransaction(async (tx) => {
        if (input.ticket === null) {
            await insertTicket(tx, session, membershipId, ticketId, number, at);
        }

        await insertMergedVersions(
            tx,
            session,
            membershipId,
            ticketId,
            input.merged ?? [],
            at,
        );

        versionId = await insertVersion(tx, session, {
            ticketId,
            kind: 'save',
            membershipId,
            at,
            basedOn: input.ticket?.basedOn ?? null,
            name: cleanName(input.name),
            snapshot: input.snapshot,
            total: input.total,
        });
    });

    return { ticketId, number, versionId };
}

export type SplitOff = {
    /** The new ticket, holding the moved lines. */
    ticketId: string;
    number: number;
    /** The cart's ticket after the split: the save of what is left. */
    keptVersionId: string;
};

/**
 * TKT-02 (ADR 0030 part 6b): splits lines off the cart's ticket into a
 * new ticket, in one transaction: the new ticket and its "split" version
 * naming the ticket it came from, then a save of what is left. Both are
 * based on the version the cart was loaded at. Any tickets added to the
 * cart are merged in the same transaction, since the lines left now hold
 * theirs.
 */
export async function splitOffTicket(
    db: PowerSyncDatabase,
    session: Session,
    membershipId: string,
    input: {
        from: { id: string; name: string | null; basedOn: string | null };
        keep: { snapshot: TicketSnapshot; total: Money };
        moved: { name: string | null; snapshot: TicketSnapshot; total: Money };
        merged?: readonly MergedSource[];
    },
): Promise<SplitOff> {
    if (
        input.keep.snapshot.lines.length === 0 ||
        input.moved.snapshot.lines.length === 0
    ) {
        throw new Error('A split leaves a line on each ticket.');
    }

    const at = new Date().toISOString();
    const ticketId = uuidv7();
    const number = await nextTicketNumber(db, session);
    let keptVersionId = '';

    await db.writeTransaction(async (tx) => {
        await insertTicket(tx, session, membershipId, ticketId, number, at);
        await insertVersion(tx, session, {
            ticketId,
            kind: 'split',
            membershipId,
            at,
            basedOn: input.from.basedOn,
            relatedTicketId: input.from.id,
            name: cleanName(input.moved.name),
            snapshot: input.moved.snapshot,
            total: input.moved.total,
        });
        await insertMergedVersions(
            tx,
            session,
            membershipId,
            input.from.id,
            input.merged ?? [],
            at,
        );
        keptVersionId = await insertVersion(tx, session, {
            ticketId: input.from.id,
            kind: 'save',
            membershipId,
            at,
            basedOn: input.from.basedOn,
            name: cleanName(input.from.name),
            snapshot: input.keep.snapshot,
            total: input.keep.total,
        });
    });

    return { ticketId, number, keptVersionId };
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
