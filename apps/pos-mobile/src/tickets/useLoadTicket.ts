import type { Money, TaxCategory } from '@pos/core';
import { useCallback } from 'react';
import { useApp } from '../app-state';
import type { CartLine } from '../cart/cart';
import { useCart } from '../cart/CartProvider';
import { useTill } from '../till/TillProvider';
import { markOpened } from './save';
import {
    parseSnapshot,
    reopenTicket,
    ticketTitle,
    type PriceChange,
    type TicketState,
    type VersionRow,
} from './tickets';

/** What Sell says after a ticket is loaded (ADR 0030). */
export type TicketNotice = {
    title: string;
    changes: PriceChange[];
    /** Two tills saved from one version: the other, to load instead. */
    other: VersionRow | null;
    state: TicketState;
};

export type LoadResult =
    | { notice: TicketNotice }
    | { problem: 'currency' | 'broken'; currency: string };

/**
 * TKT-02: puts a ticket's saved cart (its newest version, or the other of
 * two) into the cart at today's prices, and records that this till opened
 * it. Nothing is saved until the cashier saves or pays.
 */
export function useLoadTicket(
    priceOf: (line: CartLine, level: string) => Money | null,
    taxOf: (line: CartLine) => TaxCategory | null,
): (state: TicketState, version?: VersionRow) => LoadResult {
    const { db, session, cashier } = useApp();
    const cart = useCart();
    const { terms } = useTill();

    return useCallback(
        (state, version) => {
            const from = version ?? state.current;
            const snapshot = parseSnapshot(from?.cart ?? null);
            const currency = from?.currency ?? terms.currency;

            if (from === null || from === undefined || snapshot === null) {
                return { problem: 'broken', currency };
            }

            const reopened = reopenTicket(
                snapshot,
                currency,
                terms.currency,
                priceOf,
                taxOf,
            );

            if ('problem' in reopened) {
                return { problem: reopened.problem, currency };
            }

            cart.load(reopened.snapshot, {
                id: state.id,
                number: state.number,
                name: from.name,
                basedOn: from.id,
            });

            if (session !== null && cashier !== null) {
                void markOpened(db, session, cashier.membershipId, state.id);
            }

            return {
                notice: {
                    title: ticketTitle({
                        name: from.name,
                        number: state.number,
                    }),
                    changes: reopened.changes,
                    other: version === undefined ? state.other : null,
                    state,
                },
            };
        },
        [db, session, cashier, cart, terms.currency, priceOf, taxOf],
    );
}
