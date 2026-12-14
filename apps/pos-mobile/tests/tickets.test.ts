import { money, type Money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import type { CartLine } from '../src/cart/cart';
import { flagText, ticketFlagText } from '../src/receipt/receipt';
import {
    deleteNeedsApproval,
    filterTickets,
    isOld,
    parseSnapshot,
    reopenTicket,
    snapshotText,
    ticketState,
    ticketTitle,
    type TicketRow,
    type TicketSnapshot,
    type VersionRow,
} from '../src/tickets/tickets';

/*
| TKT-01 to TKT-03 (ADR 0030, ADR 0025 slice 12): an open ticket is a saved
| cart with no money taken. Each save, open, payment and deletion is an
| append-only version; every till works out the ticket from them the same
| way. Reopening reprices catalogue lines at today's prices and says what
| changed.
*/

const usd = (minor: number): Money => money('USD', minor);
const THIS_TILL = 'device-1';
const OTHER_TILL = 'device-2';

const bread: CartLine = {
    key: 'v-bread:',
    variantId: 'v-bread',
    packId: null,
    name: 'Bread',
    baseName: 'Bread',
    unit: 'each',
    unitPrice: usd(100),
    quantity: '2',
    taxCategory: { code: 'standard', rate: '15.5' },
    kind: 'item',
};

const snapshot = (lines: CartLine[] = [bread]): TicketSnapshot => ({
    lines,
    cartDiscount: null,
    level: 'retail',
    levelApprovedBy: null,
});

const ticket: TicketRow = {
    id: 't1',
    number: 7,
    device_id: THIS_TILL,
    created_by_membership_id: 'rudo',
    device_created_at: '2026-12-14T08:00:00.000Z',
};

let next = 0;

function version(
    kind: VersionRow['kind'],
    at: string,
    extra: Partial<VersionRow> = {},
): VersionRow {
    next += 1;

    return {
        id: `v${String(next).padStart(3, '0')}`,
        ticket_id: 't1',
        kind,
        based_on_id: null,
        related_ticket_id: null,
        device_id: THIS_TILL,
        device_name: 'Till 1',
        membership_id: 'rudo',
        approved_by_membership_id: null,
        name: kind === 'save' ? 'Table 4' : null,
        currency: kind === 'save' ? 'USD' : null,
        cart: kind === 'save' ? snapshotText(snapshot()) : null,
        total_minor: kind === 'save' ? 200 : null,
        sale_id: null,
        reason: null,
        flag: null,
        occurred_at: at,
        ...extra,
    };
}

const NOW = new Date('2026-12-14T09:00:00.000Z');

describe('the saved cart', () => {
    it('comes back exactly as it was saved', () => {
        const saved = snapshot([
            bread,
            {
                ...bread,
                key: 'custom-1',
                variantId: null,
                name: 'Delivery',
                kind: 'custom',
                unitPrice: usd(350),
                quantity: '1',
                note: 'Avondale',
            },
        ]);

        expect(parseSnapshot(snapshotText(saved))).toEqual(saved);
    });

    it('keeps a cart discount, a price level and who approved them', () => {
        const saved: TicketSnapshot = {
            ...snapshot(),
            cartDiscount: { discount: { percent: '10' }, approvedBy: 'tendai' },
            level: 'wholesale',
            levelApprovedBy: 'tendai',
        };

        expect(parseSnapshot(snapshotText(saved))).toEqual(saved);
    });

    it('keeps the customer the ticket is for (ADR 0031), and is not opened with one that is not an id', () => {
        const saved: TicketSnapshot = { ...snapshot(), customerId: 'rudo' };

        expect(parseSnapshot(snapshotText(saved))).toEqual(saved);
        expect(
            parseSnapshot(JSON.stringify({ ...snapshot(), customerId: 7 })),
        ).toBeNull();
    });

    it('is not opened when it is broken or holds a price that is not whole minor units', () => {
        const float = JSON.stringify({
            ...snapshot(),
            lines: [{ ...bread, unitPrice: { currency: 'USD', minor: 1.5 } }],
        });

        expect(parseSnapshot('not json')).toBeNull();
        expect(parseSnapshot(null)).toBeNull();
        expect(parseSnapshot('{"lines": "none"}')).toBeNull();
        expect(parseSnapshot(float)).toBeNull();
    });
});

describe('ticketState', () => {
    it('shows the newest save, its name, total and lines', () => {
        const first = version('save', '2026-12-14T08:00:00.000Z');
        const second = version('save', '2026-12-14T08:10:00.000Z', {
            based_on_id: first.id,
            name: 'Mai Tendai',
            total_minor: 300,
            membership_id: 'chipo',
            cart: snapshotText(snapshot([{ ...bread, quantity: '3' }])),
        });

        const state = ticketState(ticket, [second, first], THIS_TILL, NOW);

        expect(state.status).toBe('open');
        expect(state.name).toBe('Mai Tendai');
        expect(state.total).toEqual(usd(300));
        expect(state.lineCount).toBe(1);
        expect(state.savedAt).toBe('2026-12-14T08:10:00.000Z');
        expect(state.savedBy).toBe('chipo');
        expect(state.current?.id).toBe(second.id);
        expect(state.snapshot?.lines[0]?.quantity).toBe('3');
    });

    it('is paid or deleted from the first version that closed it, by device time', () => {
        const saved = version('save', '2026-12-14T08:00:00.000Z');
        const deleted = version('deleted', '2026-12-14T08:40:00.000Z');
        const paid = version('paid', '2026-12-14T08:30:00.000Z', {
            sale_id: 'sale-9',
        });

        const state = ticketState(
            ticket,
            [saved, deleted, paid],
            THIS_TILL,
            NOW,
        );

        expect(state.status).toBe('paid');
        expect(state.closedAt).toBe('2026-12-14T08:30:00.000Z');
        expect(state.saleId).toBe('sale-9');
    });

    it('says when another till opened it last, within twelve hours', () => {
        const saved = version('save', '2026-12-14T08:00:00.000Z');
        const opened = version('open', '2026-12-14T08:20:00.000Z', {
            device_id: OTHER_TILL,
            device_name: 'Till 2',
        });

        expect(
            ticketState(ticket, [saved, opened], THIS_TILL, NOW).openOn,
        ).toEqual({
            till: 'Till 2',
            at: '2026-12-14T08:20:00.000Z',
        });
    });

    it('does not say so once it was saved again, opened here, or long ago', () => {
        const saved = version('save', '2026-12-14T08:00:00.000Z');
        const opened = version('open', '2026-12-14T08:20:00.000Z', {
            device_id: OTHER_TILL,
        });
        const savedAgain = version('save', '2026-12-14T08:25:00.000Z', {
            based_on_id: saved.id,
            device_id: OTHER_TILL,
        });
        const openedHere = version('open', '2026-12-14T08:30:00.000Z');

        expect(
            ticketState(ticket, [saved, opened, savedAgain], THIS_TILL, NOW)
                .openOn,
        ).toBeNull();
        expect(
            ticketState(ticket, [saved, opened, openedHere], THIS_TILL, NOW)
                .openOn,
        ).toBeNull();
        expect(
            ticketState(
                ticket,
                [saved, opened],
                THIS_TILL,
                new Date('2026-12-15T09:00:00.000Z'),
            ).openOn,
        ).toBeNull();
    });

    it('offers the other version when two tills saved from the same one', () => {
        const base = version('save', '2026-12-14T08:00:00.000Z');
        const here = version('save', '2026-12-14T08:10:00.000Z', {
            based_on_id: base.id,
        });
        const there = version('save', '2026-12-14T08:12:00.000Z', {
            based_on_id: base.id,
            device_id: OTHER_TILL,
            device_name: 'Till 2',
        });

        const state = ticketState(ticket, [base, here, there], THIS_TILL, NOW);

        expect(state.current?.id).toBe(there.id);
        expect(state.other?.id).toBe(here.id);
    });

    it('settles once someone saves again from one of them', () => {
        const base = version('save', '2026-12-14T08:00:00.000Z');
        const here = version('save', '2026-12-14T08:10:00.000Z', {
            based_on_id: base.id,
        });
        const there = version('save', '2026-12-14T08:12:00.000Z', {
            based_on_id: base.id,
        });
        const settled = version('save', '2026-12-14T08:20:00.000Z', {
            based_on_id: there.id,
        });

        expect(
            ticketState(ticket, [base, here, there, settled], THIS_TILL, NOW)
                .other,
        ).toBeNull();
    });
});

describe('ticketTitle', () => {
    it('is the name, or the number when it has none', () => {
        const named = ticketState(
            ticket,
            [version('save', '2026-12-14T08:00:00.000Z')],
            THIS_TILL,
            NOW,
        );
        const plain = ticketState(
            ticket,
            [version('save', '2026-12-14T08:00:00.000Z', { name: null })],
            THIS_TILL,
            NOW,
        );

        expect(ticketTitle(named)).toBe('Table 4');
        expect(ticketTitle(plain)).toBe('Ticket 7');
    });
});

describe('filterTickets (TKT-03)', () => {
    const state = (
        id: string,
        number: number,
        at: string,
        extra: Partial<VersionRow> = {},
        closed?: VersionRow['kind'],
    ) =>
        ticketState(
            { ...ticket, id, number, device_created_at: at },
            [
                version('save', at, { ticket_id: id, ...extra }),
                ...(closed === undefined
                    ? []
                    : [version(closed, at, { ticket_id: id })]),
            ],
            THIS_TILL,
            NOW,
        );

    const today = state('a', 1, '2026-12-14T08:00:00.000Z');
    const earlier = state('b', 2, '2026-12-11T08:00:00.000Z', {
        membership_id: 'chipo',
    });
    const old = state('c', 3, '2026-11-20T08:00:00.000Z');
    const paid = state('d', 4, '2026-12-14T07:00:00.000Z', {}, 'paid');
    const all = [old, earlier, paid, today];

    it('lists open tickets, newest first', () => {
        expect(
            filterTickets(
                all,
                { status: 'open', cashier: null, days: 'all' },
                NOW,
            ).map((s) => s.id),
        ).toEqual(['a', 'b', 'c']);
    });

    it('filters by status, cashier and date', () => {
        expect(
            filterTickets(
                all,
                { status: 'paid', cashier: null, days: 'all' },
                NOW,
            ).map((s) => s.id),
        ).toEqual(['d']);
        expect(
            filterTickets(
                all,
                { status: 'open', cashier: 'chipo', days: 'all' },
                NOW,
            ).map((s) => s.id),
        ).toEqual(['b']);
        expect(
            filterTickets(
                all,
                { status: 'open', cashier: null, days: 'week' },
                NOW,
            ).map((s) => s.id),
        ).toEqual(['a', 'b']);
    });

    it('marks a ticket saved more than a day ago as old', () => {
        expect(isOld(today, NOW)).toBe(false);
        expect(isOld(earlier, NOW)).toBe(true);
    });
});

describe('reopenTicket', () => {
    const today = (line: CartLine): Money | null =>
        line.variantId === 'v-bread' ? usd(110) : null;
    const tax = () => ({ code: 'standard', rate: '15.5' });

    it("prices catalogue lines at today's price and lists what changed", () => {
        const reopened = reopenTicket(snapshot(), 'USD', 'USD', today, tax);

        expect(reopened).toEqual({
            snapshot: snapshot([{ ...bread, unitPrice: usd(110) }]),
            changes: [{ name: 'Bread', from: usd(100), to: usd(110) }],
        });
    });

    it('keeps custom amounts, typed open prices and overridden prices', () => {
        const kept: CartLine[] = [
            {
                ...bread,
                key: 'c1',
                variantId: null,
                kind: 'custom',
                name: 'Delivery',
                unitPrice: usd(350),
            },
            { ...bread, typedPrice: true, unitPrice: usd(90) },
            {
                ...bread,
                listPrice: usd(100),
                unitPrice: usd(80),
                approvedBy: 'tendai',
            },
        ];

        expect(reopenTicket(snapshot(kept), 'USD', 'USD', today, tax)).toEqual({
            snapshot: snapshot(kept),
            changes: [],
        });
    });

    it('takes the VAT rate in force today', () => {
        const reopened = reopenTicket(snapshot(), 'USD', 'USD', today, () => ({
            code: 'standard',
            rate: '16',
        }));

        expect(
            'snapshot' in reopened && reopened.snapshot.lines[0]?.taxCategory,
        ).toEqual({
            code: 'standard',
            rate: '16',
        });
    });

    it('reprices every line in the till currency when it is all catalogue items', () => {
        const zwg = (line: CartLine) =>
            line.variantId === 'v-bread' ? money('ZWG', 4400) : null;

        expect(reopenTicket(snapshot(), 'USD', 'ZWG', zwg, tax)).toEqual({
            snapshot: snapshot([{ ...bread, unitPrice: money('ZWG', 4400) }]),
            changes: [
                { name: 'Bread', from: usd(100), to: money('ZWG', 4400) },
            ],
        });
    });

    it("will not open in another currency what only the ticket's currency can price", () => {
        const custom = { ...bread, variantId: null, kind: 'custom' as const };
        const fixed: TicketSnapshot = {
            ...snapshot(),
            cartDiscount: { discount: { fixed: usd(50) }, approvedBy: null },
        };

        expect(
            reopenTicket(snapshot([custom]), 'USD', 'ZWG', today, tax),
        ).toEqual({ problem: 'currency' });
        expect(
            reopenTicket(fixed, 'USD', 'ZWG', () => money('ZWG', 4400), tax),
        ).toEqual({ problem: 'currency' });
        expect(reopenTicket(snapshot(), 'USD', 'ZWG', () => null, tax)).toEqual(
            { problem: 'currency' },
        );
    });
});

describe('deleteNeedsApproval (EMP-05, LPV-01)', () => {
    const saved = (by: string) =>
        version('save', '2026-12-14T08:00:00.000Z', { membership_id: by });

    it('lets the cashier who saved it delete it alone within ten minutes', () => {
        const state = ticketState(ticket, [saved('rudo')], THIS_TILL, NOW);

        expect(
            deleteNeedsApproval(
                state,
                'rudo',
                new Date('2026-12-14T08:09:00.000Z'),
            ),
        ).toBe(false);
        expect(
            deleteNeedsApproval(
                state,
                'rudo',
                new Date('2026-12-14T08:11:00.000Z'),
            ),
        ).toBe(true);
    });

    it("needs approval for someone else's ticket", () => {
        const state = ticketState(ticket, [saved('rudo')], THIS_TILL, NOW);

        expect(
            deleteNeedsApproval(
                state,
                'chipo',
                new Date('2026-12-14T08:01:00.000Z'),
            ),
        ).toBe(true);
    });

    it('needs approval once someone else saved it last', () => {
        const state = ticketState(
            ticket,
            [
                saved('rudo'),
                version('save', '2026-12-14T08:02:00.000Z', {
                    membership_id: 'chipo',
                }),
            ],
            THIS_TILL,
            NOW,
        );

        expect(
            deleteNeedsApproval(
                state,
                'rudo',
                new Date('2026-12-14T08:03:00.000Z'),
            ),
        ).toBe(true);
    });

    it('needs nothing for an empty ticket', () => {
        const empty = version('save', '2026-12-14T08:00:00.000Z', {
            cart: snapshotText(snapshot([])),
        });
        const state = ticketState(ticket, [empty], THIS_TILL, NOW);

        expect(deleteNeedsApproval(state, 'chipo', NOW)).toBe(false);
    });
});

describe('flags in plain words (ADR 0030)', () => {
    it("says what happened to a ticket's version and to a sale that paid a closed ticket", () => {
        expect(ticketFlagText('ticket_two_tills')).toBe(
            'It was changed on two tills at once. Check its lines.',
        );
        expect(ticketFlagText('ticket_approval_missing')).toBe(
            "It was deleted without a manager's approval.",
        );
        expect(flagText('ticket_closed')).toContain('already paid or deleted');
    });
});
