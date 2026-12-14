import { useMemo } from 'react';
import { useApp, useSession } from '../app-state';
import { useRows } from '../db/hooks';
import { TILL_OPEN_TICKETS, TILL_TICKET_MERGE } from '../sync/connector';
import {
    ticketState,
    type TicketRow,
    type TicketState,
    type VersionRow,
} from './tickets';

export type Tickets = {
    /** The TillOpenTickets flag (features.till_open_tickets, ADR 0030). */
    on: boolean;
    /**
     * Merging and splitting (TKT-02): the TillTicketMerge flag
     * (features.till_ticket_merge, ADR 0030 part 6b), with TillOpenTickets.
     */
    merge: boolean;
    /** This shop's tickets the till holds: open, and closed in the last week. */
    states: TicketState[];
    /** How many are open, for the Sell button. */
    open: number;
    /** Staff names by membership, for "Saved by" and the cashier filter. */
    names: ReadonlyMap<string, string>;
};

/** TKT-01 to TKT-03: this shop's open tickets, worked out from their versions. */
export function useTickets(): Tickets {
    const { db } = useApp();
    const session = useSession();
    const storeId = session.device.store_id;
    const flag = useRows<{ id: string; value: string | null }>(
        db,
        'SELECT id, value FROM device_settings WHERE id IN (?, ?)',
        [TILL_OPEN_TICKETS, TILL_TICKET_MERGE],
    );
    const tickets = useRows<TicketRow>(
        db,
        `SELECT id, number, device_id, created_by_membership_id, device_created_at
         FROM open_tickets WHERE store_id = ?`,
        [storeId],
    );
    const versions = useRows<VersionRow>(
        db,
        `SELECT id, ticket_id, kind, based_on_id, related_ticket_id, device_id, device_name, membership_id,
            approved_by_membership_id, name, currency, cart, total_minor, sale_id, reason, flag, occurred_at
         FROM open_ticket_versions
         WHERE ticket_id IN (SELECT id FROM open_tickets WHERE store_id = ?)`,
        [storeId],
    );
    const staff = useRows<{ id: string; display_name: string | null }>(
        db,
        'SELECT id, display_name FROM memberships',
    );

    return useMemo(() => {
        const now = new Date();
        const states = tickets.map((ticket) =>
            ticketState(ticket, versions, session.device.id, now),
        );

        const on = flag.some(
            (f) => f.id === TILL_OPEN_TICKETS && f.value === '1',
        );

        return {
            on,
            merge:
                on &&
                flag.some((f) => f.id === TILL_TICKET_MERGE && f.value === '1'),
            states,
            open: states.filter((s) => s.status === 'open').length,
            names: new Map(
                staff.map((m) => [m.id, m.display_name ?? ''] as const),
            ),
        };
    }, [flag, tickets, versions, staff, session.device.id]);
}
