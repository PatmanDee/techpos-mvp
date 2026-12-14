import { money, type Money, type TaxCategory } from '@pos/core';
import { reprice, type CartLine } from '../cart/cart';
import type { CartDiscount } from '../cart/CartProvider';
import { t } from '../i18n';

/**
 * Open tickets on the till (TKT-01 to TKT-03, ADR 0030, ADR 0025 slice 12):
 * a cart saved with no money taken. Every save, open, payment and deletion
 * is an append-only version, uploaded and shared with every till in the
 * shop; each till works the ticket out from its versions the same way.
 * No money arithmetic: totals come from @pos/core when the cart is loaded.
 * Pure, so tested on Node.
 */

/** The cart as a ticket keeps it; JSON, money in whole minor units. */
export type TicketSnapshot = {
    lines: CartLine[];
    cartDiscount: CartDiscount | null;
    /** retail, wholesale or a custom level's id (POS-12). */
    level: string;
    levelApprovedBy: string | null;
    /** ADR 0031, CUS-03: the customer the ticket is for; older tickets have none. */
    customerId?: string | null;
};

export type TicketRow = {
    id: string;
    number: number;
    device_id: string | null;
    created_by_membership_id: string | null;
    device_created_at: string;
};

/** merged and split: TKT-02, ADR 0030 part 6b. */
export type VersionKind =
    | 'save'
    | 'open'
    | 'paid'
    | 'deleted'
    | 'merged'
    | 'split';

export type VersionRow = {
    id: string;
    ticket_id: string;
    kind: VersionKind;
    based_on_id: string | null;
    /** merged: the ticket it went into; split: the ticket it came from. */
    related_ticket_id: string | null;
    device_id: string | null;
    device_name: string | null;
    membership_id: string | null;
    approved_by_membership_id: string | null;
    name: string | null;
    currency: string | null;
    /** A save's or split's TicketSnapshot as JSON text. */
    cart: string | null;
    total_minor: number | null;
    sale_id: string | null;
    reason: string | null;
    flag: string | null;
    occurred_at: string;
};

export type TicketStatus = 'open' | 'paid' | 'deleted' | 'merged';

/**
 * TKT-02, ADR 0030 part 6b: what went wrong when tills merged or split
 * tickets offline, worked out from the versions.
 *
 * - changedAfterMerge: on a merged ticket, another till saved it after the
 *   version that was merged; its newest lines are on no open ticket.
 * - mergedIntoClosed: on a merged ticket, the ticket it went into was
 *   already paid, deleted or merged; its lines are on no open ticket.
 * - sourceClosed: on a ticket, a ticket merged into it had already been
 *   paid, deleted or merged elsewhere; those lines may be charged twice.
 * - splitFromClosed: on a split ticket, the ticket it came from had
 *   already been paid, deleted or merged; its lines may be charged twice.
 */
export type TicketWarning =
    | { kind: 'changedAfterMerge'; till: string }
    | { kind: 'mergedIntoClosed'; ticketId: string }
    | { kind: 'sourceClosed'; ticketId: string }
    | { kind: 'splitFromClosed'; ticketId: string };

export type TicketState = {
    id: string;
    number: number;
    status: TicketStatus;
    /** The newest save (or the split that started it) by device time: what every till shows. */
    current: VersionRow | null;
    snapshot: TicketSnapshot | null;
    name: string | null;
    currency: string | null;
    total: Money | null;
    lineCount: number;
    createdAt: string;
    createdBy: string | null;
    savedAt: string;
    savedBy: string | null;
    closedAt: string | null;
    saleId: string | null;
    /** Another till opened it last, within twelve hours. */
    openOn: { till: string; at: string } | null;
    /** Two tills saved from the same version: the one not shown. */
    other: VersionRow | null;
    /** TKT-02: the ticket its lines went into, once merged. */
    mergedInto: string | null;
    /** TKT-02: the ticket it was split from. */
    splitFrom: string | null;
    warnings: TicketWarning[];
};

/** How long "Open on Till 2" holds after that till opened it. */
const OPEN_ON_HOURS = 12;

/** A ticket saved longer ago than this is marked old. */
const OLD_HOURS = 24;

/** EMP-05: the cashier who saved a ticket may delete it alone this long. */
export const OWN_DELETE_MINUTES = 10;

export function snapshotText(snapshot: TicketSnapshot): string {
    return JSON.stringify(snapshot);
}

/** The saved cart, or null when it is broken or not in whole minor units. */
export function parseSnapshot(text: string | null): TicketSnapshot | null {
    if (text === null) {
        return null;
    }

    let value: unknown;

    try {
        value = JSON.parse(text);
    } catch {
        return null;
    }

    if (!isRecord(value) || !Array.isArray(value.lines)) {
        return null;
    }

    if (
        !value.lines.every(isLine) ||
        typeof value.level !== 'string' ||
        !(value.cartDiscount === null || isRecord(value.cartDiscount)) ||
        !(
            value.customerId === undefined ||
            value.customerId === null ||
            typeof value.customerId === 'string'
        )
    ) {
        return null;
    }

    return value as TicketSnapshot;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isMoney(value: unknown): boolean {
    return (
        isRecord(value) &&
        typeof value.currency === 'string' &&
        Number.isSafeInteger(value.minor)
    );
}

function isLine(value: unknown): boolean {
    return (
        isRecord(value) &&
        typeof value.key === 'string' &&
        typeof value.name === 'string' &&
        typeof value.quantity === 'string' &&
        (value.kind === 'item' || value.kind === 'custom') &&
        (value.variantId === null || typeof value.variantId === 'string') &&
        isMoney(value.unitPrice) &&
        (value.listPrice === undefined || isMoney(value.listPrice)) &&
        isRecord(value.taxCategory) &&
        typeof value.taxCategory.code === 'string' &&
        typeof value.taxCategory.rate === 'string'
    );
}

/** Device time, then id (UUIDv7, so time-ordered too). */
function byTime(a: VersionRow, b: VersionRow): number {
    return a.occurred_at === b.occurred_at
        ? a.id.localeCompare(b.id)
        : Date.parse(a.occurred_at) - Date.parse(b.occurred_at);
}

/**
 * One ticket as every till sees it, from its versions.
 *
 * @param thisDevice The till asking, so "open on" names only other tills.
 */
export function ticketState(
    ticket: TicketRow,
    versions: readonly VersionRow[],
    thisDevice: string,
    now: Date,
): TicketState {
    const mine = versions.filter((v) => v.ticket_id === ticket.id).sort(byTime);
    const saves = mine.filter((v) => v.kind === 'save' || v.kind === 'split');
    const current = saves.at(-1) ?? null;
    const closing = closingOf(ticket.id, versions);
    const snapshot = parseSnapshot(current?.cart ?? null);
    const lastTouch = mine
        .filter(
            (v) => v.kind === 'save' || v.kind === 'split' || v.kind === 'open',
        )
        .at(-1);
    const openOn =
        lastTouch !== undefined &&
        lastTouch.kind === 'open' &&
        lastTouch.device_id !== thisDevice &&
        now.getTime() - Date.parse(lastTouch.occurred_at) <
            OPEN_ON_HOURS * 3_600_000
            ? { till: lastTouch.device_name ?? '', at: lastTouch.occurred_at }
            : null;
    const other =
        current === null
            ? null
            : (saves
                  .filter(
                      (v) =>
                          v.id !== current.id &&
                          v.based_on_id === current.based_on_id,
                  )
                  .at(-1) ?? null);

    const split = mine.find((v) => v.kind === 'split');

    return {
        id: ticket.id,
        number: ticket.number,
        status:
            closing === undefined
                ? 'open'
                : closing.kind === 'paid'
                  ? 'paid'
                  : closing.kind === 'merged'
                    ? 'merged'
                    : 'deleted',
        current,
        snapshot,
        name: current?.name ?? null,
        currency: current?.currency ?? null,
        total:
            current?.currency !== null &&
            current?.currency !== undefined &&
            current.total_minor !== null
                ? money(current.currency, current.total_minor)
                : null,
        lineCount: snapshot?.lines.length ?? 0,
        createdAt: ticket.device_created_at,
        createdBy: ticket.created_by_membership_id,
        savedAt: current?.occurred_at ?? ticket.device_created_at,
        savedBy: current?.membership_id ?? ticket.created_by_membership_id,
        closedAt: closing?.occurred_at ?? null,
        saleId: closing?.sale_id ?? null,
        openOn,
        other,
        mergedInto:
            closing?.kind === 'merged' ? closing.related_ticket_id : null,
        splitFrom: split?.related_ticket_id ?? null,
        warnings: warningsOf(ticket.id, current, closing, split, versions),
    };
}

/** The first version by device time that paid, deleted or merged a ticket. */
function closingOf(
    ticketId: string,
    versions: readonly VersionRow[],
): VersionRow | undefined {
    return versions
        .filter(
            (v) =>
                v.ticket_id === ticketId &&
                (v.kind === 'paid' ||
                    v.kind === 'deleted' ||
                    v.kind === 'merged'),
        )
        .sort(byTime)[0];
}

/** Whether a ticket was closed by another version before `version`, by device time. */
function closedBefore(
    ticketId: string | null,
    version: VersionRow,
    versions: readonly VersionRow[],
): boolean {
    if (ticketId === null) {
        return false;
    }

    const closing = closingOf(ticketId, versions);

    // Strictly earlier: a sale that pays a ticket writes the merges it
    // holds at the same moment, and those must not count.
    return (
        closing !== undefined &&
        closing.id !== version.id &&
        Date.parse(closing.occurred_at) < Date.parse(version.occurred_at)
    );
}

function warningsOf(
    ticketId: string,
    current: VersionRow | null,
    closing: VersionRow | undefined,
    split: VersionRow | undefined,
    versions: readonly VersionRow[],
): TicketWarning[] {
    const warnings: TicketWarning[] = [];

    if (closing?.kind === 'merged') {
        if (current !== null && current.id !== closing.based_on_id) {
            warnings.push({
                kind: 'changedAfterMerge',
                till: current.device_name ?? '',
            });
        }

        if (closedBefore(closing.related_ticket_id, closing, versions)) {
            warnings.push({
                kind: 'mergedIntoClosed',
                ticketId: closing.related_ticket_id ?? '',
            });
        }
    }

    for (const merged of versions) {
        if (
            merged.kind === 'merged' &&
            merged.related_ticket_id === ticketId &&
            closingOf(merged.ticket_id, versions)?.id !== merged.id
        ) {
            warnings.push({ kind: 'sourceClosed', ticketId: merged.ticket_id });
        }
    }

    if (
        split !== undefined &&
        closedBefore(split.related_ticket_id, split, versions)
    ) {
        warnings.push({
            kind: 'splitFromClosed',
            ticketId: split.related_ticket_id ?? '',
        });
    }

    return warnings;
}

/** Warnings whose lines are on no open ticket, so the till offers to copy them. */
export function linesLost(state: Pick<TicketState, 'warnings'>): boolean {
    return state.warnings.some(
        (w) => w.kind === 'changedAfterMerge' || w.kind === 'mergedIntoClosed',
    );
}

/** "Table 4", or "Ticket 7" when it has no name (TKT-01). */
export function ticketTitle(
    state: Pick<TicketState, 'name' | 'number'>,
): string {
    return state.name ?? t('tickets.number', { number: state.number });
}

export type TicketFilter = {
    status: TicketStatus;
    /** Who saved or created it; null for everyone. */
    cashier: string | null;
    /** today, the last seven days, or everything the till holds. */
    days: 'today' | 'week' | 'all';
};

/** TKT-03: the tickets to list, newest save first. */
export function filterTickets(
    states: readonly TicketState[],
    filter: TicketFilter,
    now: Date,
): TicketState[] {
    const from =
        filter.days === 'today'
            ? new Date(
                  now.getFullYear(),
                  now.getMonth(),
                  now.getDate(),
              ).getTime()
            : filter.days === 'week'
              ? now.getTime() - 7 * 86_400_000
              : null;

    return states
        .filter(
            (s) =>
                s.status === filter.status &&
                (filter.cashier === null ||
                    s.savedBy === filter.cashier ||
                    s.createdBy === filter.cashier) &&
                (from === null || Date.parse(s.savedAt) >= from),
        )
        .sort((a, b) => Date.parse(b.savedAt) - Date.parse(a.savedAt));
}

export function isOld(state: Pick<TicketState, 'savedAt'>, now: Date): boolean {
    return now.getTime() - Date.parse(state.savedAt) > OLD_HOURS * 3_600_000;
}

export type PriceChange = { name: string; from: Money; to: Money };

export type Reopened =
    | { snapshot: TicketSnapshot; changes: PriceChange[] }
    | { problem: 'currency' };

/**
 * A ticket back in the cart at today's prices (ADR 0030). Catalogue lines
 * take the till's price at the ticket's level and today's VAT rate; custom
 * amounts, typed open prices and overridden prices stay as saved, with
 * their approvals. In another currency every line must be a catalogue item
 * the till can price, with no fixed-amount discount; otherwise it does not
 * open.
 */
export function reopenTicket(
    snapshot: TicketSnapshot,
    ticketCurrency: string,
    tillCurrency: string,
    priceOf: (line: CartLine, level: string) => Money | null,
    taxOf: (line: CartLine) => TaxCategory | null,
): Reopened {
    const switching = ticketCurrency !== tillCurrency;

    if (
        switching &&
        (snapshot.lines.some(
            (line) =>
                line.kind !== 'item' ||
                line.typedPrice === true ||
                line.listPrice !== undefined ||
                (line.discount !== undefined && 'fixed' in line.discount) ||
                priceOf(line, snapshot.level) === null,
        ) ||
            (snapshot.cartDiscount !== null &&
                'fixed' in snapshot.cartDiscount.discount))
    ) {
        return { problem: 'currency' };
    }

    const lines = reprice(snapshot.lines, (line) =>
        priceOf(line, snapshot.level),
    ).map((line) => {
        const tax = line.kind === 'item' ? taxOf(line) : null;

        return tax === null ? line : { ...line, taxCategory: tax };
    });
    const changes = lines.flatMap((line, i): PriceChange[] => {
        const before = snapshot.lines[i]?.unitPrice;

        return before !== undefined &&
            (before.minor !== line.unitPrice.minor ||
                before.currency !== line.unitPrice.currency)
            ? [{ name: line.name, from: before, to: line.unitPrice }]
            : [];
    });

    return { snapshot: { ...snapshot, lines }, changes };
}

/**
 * EMP-05, LPV-01: whether deleting needs a reason and someone who may void.
 * Mirrors App\Domain\Tickets\Actions\RecordTicket: not for an empty ticket,
 * nor for the cashier who created and last saved it, within ten minutes.
 */
export function deleteNeedsApproval(
    state: TicketState,
    membershipId: string,
    now: Date,
): boolean {
    if (state.lineCount === 0) {
        return false;
    }

    return !(
        state.createdBy === membershipId &&
        state.savedBy === membershipId &&
        now.getTime() - Date.parse(state.createdAt) <=
            OWN_DELETE_MINUTES * 60_000
    );
}

/** TKT-02: another ticket's title from the till's list, or "another ticket" once it has left the till. */
export function titleOf(
    states: readonly TicketState[],
    id: string | null,
): string {
    const state = states.find((s) => s.id === id);

    return state === undefined
        ? t('tickets.anotherTicket')
        : ticketTitle(state);
}

/** TKT-02: a warning on a merged or split ticket, in plain words. */
export function warningText(
    warning: TicketWarning,
    states: readonly TicketState[],
): string {
    switch (warning.kind) {
        case 'changedAfterMerge':
            return t('tickets.warn.changedAfterMerge', { till: warning.till });
        case 'mergedIntoClosed':
            return t('tickets.warn.mergedIntoClosed', {
                ticket: titleOf(states, warning.ticketId),
            });
        case 'sourceClosed':
            return t('tickets.warn.sourceClosed', {
                ticket: titleOf(states, warning.ticketId),
            });
        case 'splitFromClosed':
            return t('tickets.warn.splitFromClosed', {
                ticket: titleOf(states, warning.ticketId),
            });
    }
}
