import { money, type Money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import type { CartLine } from '../src/cart/cart';
import { ticketFlagText } from '../src/receipt/receipt';
import { mergeTickets, splitTicket } from '../src/tickets/merge';
import {
    filterTickets,
    linesLost,
    snapshotText,
    ticketState,
    titleOf,
    warningText,
    type TicketRow,
    type TicketSnapshot,
    type VersionRow,
} from '../src/tickets/tickets';

/*
| TKT-02 (ADR 0030 part 6b, ADR 0025 slice 13): merging open tickets into
| the one in the cart, and splitting lines or part quantities off into a
| new ticket. No money arithmetic: quantities are exact decimals, totals
| come from @pos/core, and a fixed discount is never shared out. Every till
| works out from the versions which tickets were merged or split, and what
| went wrong when tills did it offline.
*/

const usd = (minor: number): Money => money('USD', minor);
const THIS_TILL = 'device-1';
const OTHER_TILL = 'device-2';

const bread: CartLine = {
    key: 'v-bread:',
    variantId: 'v-bread',
    packId: null,
    name: 'Bread',
    unit: 'each',
    unitPrice: usd(100),
    quantity: '2',
    taxCategory: { code: 'standard', rate: '15.5' },
    kind: 'item',
};

const milk: CartLine = {
    ...bread,
    key: 'v-milk:',
    variantId: 'v-milk',
    name: 'Milk',
    unitPrice: usd(150),
    quantity: '1',
};

const sugar: CartLine = {
    ...bread,
    key: 'v-sugar:',
    variantId: 'v-sugar',
    name: 'Sugar',
    unit: 'kg',
    unitPrice: usd(200),
    quantity: '1.5',
};

const snapshot = (
    lines: CartLine[],
    extra: Partial<TicketSnapshot> = {},
): TicketSnapshot => ({
    lines,
    cartDiscount: null,
    level: 'retail',
    levelApprovedBy: null,
    ...extra,
});

describe('mergeTickets', () => {
    it('refuses tickets for two different customers, and takes the customer of a ticket that has one (ADR 0031)', () => {
        expect(
            mergeTickets(
                snapshot([bread], { customerId: 'rudo' }),
                snapshot([milk], { customerId: 'tendai' }),
            ),
        ).toEqual({ problem: 'customer' });
        expect(
            mergeTickets(
                snapshot([bread]),
                snapshot([milk], { customerId: 'rudo' }),
            ),
        ).toEqual({
            snapshot: snapshot([bread, milk], { customerId: 'rudo' }),
        });
    });

    it("adds the other ticket's lines, combining plain lines of the same item and price", () => {
        const result = mergeTickets(
            snapshot([bread]),
            snapshot([{ ...bread, quantity: '3' }, milk]),
        );

        expect(result).toEqual({
            snapshot: snapshot([{ ...bread, quantity: '5' }, milk]),
        });
    });

    it('keeps lines apart that have a note, a discount, an override or another price', () => {
        const noted = { ...bread, note: 'Sliced' };
        const dearer = { ...bread, unitPrice: usd(120) };
        const discounted: CartLine = { ...bread, discount: { percent: '10' } };
        const result = mergeTickets(
            snapshot([bread]),
            snapshot([noted, dearer, discounted]),
        );

        expect(result).toEqual({
            snapshot: snapshot([bread, noted, dearer, discounted]),
        });
    });

    it('adds measured quantities exactly', () => {
        const result = mergeTickets(
            snapshot([sugar]),
            snapshot([{ ...sugar, quantity: '0.255' }]),
        );

        expect(result).toEqual({
            snapshot: snapshot([{ ...sugar, quantity: '1.755' }]),
        });
    });

    it('will not merge tickets at different price levels', () => {
        expect(
            mergeTickets(
                snapshot([bread]),
                snapshot([milk], { level: 'wholesale' }),
            ),
        ).toEqual({ problem: 'level' });
    });

    it('merges only when the cart discounts are the same: none, or the same percentage', () => {
        const tenOff = { discount: { percent: '10' }, approvedBy: 'tendai' };
        const fiveOff = { discount: { percent: '5' }, approvedBy: null };
        const dollarOff = { discount: { fixed: usd(100) }, approvedBy: null };

        expect(
            mergeTickets(
                snapshot([bread], { cartDiscount: tenOff }),
                snapshot([milk], {
                    cartDiscount: { ...tenOff, approvedBy: null },
                }),
            ),
        ).toEqual({
            snapshot: snapshot([bread, milk], { cartDiscount: tenOff }),
        });
        expect(
            mergeTickets(
                snapshot([bread]),
                snapshot([milk], { cartDiscount: tenOff }),
            ),
        ).toEqual({ problem: 'discount' });
        expect(
            mergeTickets(
                snapshot([bread], { cartDiscount: tenOff }),
                snapshot([milk], { cartDiscount: fiveOff }),
            ),
        ).toEqual({ problem: 'discount' });
        expect(
            mergeTickets(
                snapshot([bread], { cartDiscount: dollarOff }),
                snapshot([milk], { cartDiscount: dollarOff }),
            ),
        ).toEqual({ problem: 'discount' });
    });
});

describe('splitTicket', () => {
    it('moves whole lines and part quantities, keeping the rest', () => {
        const result = splitTicket(
            snapshot([{ ...bread, quantity: '3' }, milk]),
            ['1', '1'],
        );

        expect(result).toEqual({
            keep: snapshot([{ ...bread, quantity: '2' }]),
            moved: snapshot([{ ...bread, quantity: '1' }, milk]),
            discountStays: false,
        });
    });

    it('moves part of a measured line exactly, and whole items only in whole numbers', () => {
        expect(splitTicket(snapshot([sugar, bread]), ['0.5', '0'])).toEqual({
            keep: snapshot([{ ...sugar, quantity: '1' }, bread]),
            moved: snapshot([{ ...sugar, quantity: '0.5' }]),
            discountStays: false,
        });
        expect(splitTicket(snapshot([bread, milk]), ['0.5', '0'])).toEqual({
            problem: 'quantity',
        });
        expect(splitTicket(snapshot([bread, milk]), ['3', '0'])).toEqual({
            problem: 'quantity',
        });
        expect(splitTicket(snapshot([bread, milk]), ['1'])).toEqual({
            problem: 'quantity',
        });
    });

    it('needs something moved and something left', () => {
        expect(splitTicket(snapshot([bread, milk]), ['0', '0'])).toEqual({
            problem: 'nothing',
        });
        expect(splitTicket(snapshot([bread, milk]), ['2', '1'])).toEqual({
            problem: 'everything',
        });
    });

    it('keeps percentages, overrides and approvals on both parts, and never shares out a fixed amount', () => {
        const overridden: CartLine = {
            ...bread,
            quantity: '4',
            unitPrice: usd(90),
            listPrice: usd(100),
            approvedBy: 'tendai',
            discount: { percent: '5' },
        };
        const fixed: CartLine = {
            ...milk,
            quantity: '2',
            discount: { fixed: usd(50) },
        };

        expect(splitTicket(snapshot([overridden, milk]), ['1', '0'])).toEqual({
            keep: snapshot([{ ...overridden, quantity: '3' }, milk]),
            moved: snapshot([{ ...overridden, quantity: '1' }]),
            discountStays: false,
        });
        expect(splitTicket(snapshot([fixed, bread]), ['1', '0'])).toEqual({
            problem: 'fixed',
        });
        expect(splitTicket(snapshot([fixed, bread]), ['2', '0'])).toEqual({
            keep: snapshot([bread]),
            moved: snapshot([fixed]),
            discountStays: false,
        });
    });

    it('takes a percentage cart discount and the price level to both, and leaves a fixed one where it was', () => {
        const percent = { discount: { percent: '10' }, approvedBy: 'tendai' };
        const fixed = { discount: { fixed: usd(100) }, approvedBy: null };
        const level = { level: 'wholesale', levelApprovedBy: 'tendai' };

        expect(
            splitTicket(
                snapshot([bread, milk], { cartDiscount: percent, ...level }),
                ['0', '1'],
            ),
        ).toEqual({
            keep: snapshot([bread], { cartDiscount: percent, ...level }),
            moved: snapshot([milk], { cartDiscount: percent, ...level }),
            discountStays: false,
        });
        expect(
            splitTicket(snapshot([bread, milk], { cartDiscount: fixed }), [
                '0',
                '1',
            ]),
        ).toEqual({
            keep: snapshot([bread], { cartDiscount: fixed }),
            moved: snapshot([milk]),
            discountStays: true,
        });
    });
});

const row = (id: string, number: number): TicketRow => ({
    id,
    number,
    device_id: THIS_TILL,
    created_by_membership_id: 'rudo',
    device_created_at: '2026-12-14T08:00:00.000Z',
});

let next = 0;

function version(
    ticketId: string,
    kind: VersionRow['kind'],
    at: string,
    extra: Partial<VersionRow> = {},
): VersionRow {
    next += 1;
    const cart = kind === 'save' || kind === 'split';

    return {
        id: `v${String(next).padStart(3, '0')}`,
        ticket_id: ticketId,
        kind,
        based_on_id: null,
        related_ticket_id: null,
        device_id: THIS_TILL,
        device_name: 'Till 1',
        membership_id: 'rudo',
        approved_by_membership_id: null,
        name: null,
        currency: cart ? 'USD' : null,
        cart: cart ? snapshotText(snapshot([bread])) : null,
        total_minor: cart ? 200 : null,
        sale_id: null,
        reason: null,
        flag: null,
        occurred_at: at,
        ...extra,
    };
}

const NOW = new Date('2026-12-14T12:00:00.000Z');
const state = (ticket: TicketRow, versions: VersionRow[]) =>
    ticketState(ticket, versions, THIS_TILL, NOW);

describe('ticketState after a merge or split', () => {
    const t4 = row('t4', 4);
    const t5 = row('t5', 5);

    it('is merged into the other ticket, which lists nothing wrong', () => {
        const s4 = version('t4', 'save', '2026-12-14T08:00:00.000Z');
        const s5 = version('t5', 'save', '2026-12-14T08:01:00.000Z');
        const merged = version('t5', 'merged', '2026-12-14T09:00:00.000Z', {
            related_ticket_id: 't4',
            based_on_id: s5.id,
        });
        const all = [
            s4,
            s5,
            merged,
            version('t4', 'save', '2026-12-14T09:00:00.000Z', {
                based_on_id: s4.id,
            }),
        ];

        expect(state(t5, all)).toMatchObject({
            status: 'merged',
            mergedInto: 't4',
            closedAt: merged.occurred_at,
            warnings: [],
        });
        expect(state(t4, all)).toMatchObject({
            status: 'open',
            mergedInto: null,
            warnings: [],
        });
        expect(
            filterTickets(
                [state(t4, all), state(t5, all)],
                { status: 'merged', cashier: null, days: 'all' },
                NOW,
            ).map((s) => s.id),
        ).toEqual(['t5']);
    });

    it('says when another till changed it after the merge, so its lines can be copied', () => {
        const s5 = version('t5', 'save', '2026-12-14T08:01:00.000Z');
        const later = version('t5', 'save', '2026-12-14T09:30:00.000Z', {
            based_on_id: s5.id,
            device_id: OTHER_TILL,
            device_name: 'Till 2',
        });
        const merged = version('t5', 'merged', '2026-12-14T09:00:00.000Z', {
            related_ticket_id: 't4',
            based_on_id: s5.id,
        });

        expect(state(t5, [s5, merged, later])).toMatchObject({
            status: 'merged',
            current: later,
            warnings: [{ kind: 'changedAfterMerge', till: 'Till 2' }],
        });
    });

    it('says when it was merged into a ticket already paid, and the other ticket that its lines may be charged twice', () => {
        const s4 = version('t4', 'save', '2026-12-14T08:00:00.000Z');
        const s5 = version('t5', 'save', '2026-12-14T08:01:00.000Z');
        const paid4 = version('t4', 'paid', '2026-12-14T08:30:00.000Z', {
            sale_id: 'sale-1',
            device_id: OTHER_TILL,
        });
        const merged = version('t5', 'merged', '2026-12-14T09:00:00.000Z', {
            related_ticket_id: 't4',
            based_on_id: s5.id,
        });

        expect(state(t5, [s4, s5, paid4, merged]).warnings).toEqual([
            { kind: 'mergedIntoClosed', ticketId: 't4' },
        ]);
    });

    it('warns the ticket a source went into when that source was already paid or merged elsewhere', () => {
        const t6 = row('t6', 6);
        const s5 = version('t5', 'save', '2026-12-14T08:01:00.000Z');
        const first = version('t5', 'merged', '2026-12-14T09:00:00.000Z', {
            related_ticket_id: 't6',
            based_on_id: s5.id,
            device_id: OTHER_TILL,
        });
        const second = version('t5', 'merged', '2026-12-14T09:05:00.000Z', {
            related_ticket_id: 't4',
            based_on_id: s5.id,
        });
        const all = [
            version('t4', 'save', '2026-12-14T08:00:00.000Z'),
            version('t6', 'save', '2026-12-14T08:00:00.000Z'),
            s5,
            first,
            second,
        ];

        expect(state(t4, all).warnings).toEqual([
            { kind: 'sourceClosed', ticketId: 't5' },
        ]);
        expect(state(t6, all).warnings).toEqual([]);
        expect(state(t5, all)).toMatchObject({ mergedInto: 't6' });
    });

    it('starts a split ticket from its split version, and warns when the source was already paid', () => {
        const t9 = row('t9', 9);
        const s4 = version('t4', 'save', '2026-12-14T08:00:00.000Z');
        const split = version('t9', 'split', '2026-12-14T09:00:00.000Z', {
            related_ticket_id: 't4',
            based_on_id: s4.id,
            name: 'Rudo',
        });

        expect(state(t9, [s4, split])).toMatchObject({
            status: 'open',
            splitFrom: 't4',
            current: split,
            name: 'Rudo',
            lineCount: 1,
            warnings: [],
        });

        const paid4 = version('t4', 'paid', '2026-12-14T08:30:00.000Z', {
            sale_id: 'sale-1',
        });

        expect(state(t9, [s4, paid4, split]).warnings).toEqual([
            { kind: 'splitFromClosed', ticketId: 't4' },
        ]);
    });
});

describe('warnings in plain words', () => {
    it("names the other ticket from the till's list, or says another ticket once it has left", () => {
        const s4 = version('t4', 'save', '2026-12-14T08:00:00.000Z', {
            name: 'Table 4',
        });
        const states = [state(row('t4', 4), [s4])];

        expect(titleOf(states, 't4')).toBe('Table 4');
        expect(titleOf(states, 'gone')).toBe('another ticket');
        expect(
            warningText({ kind: 'sourceClosed', ticketId: 't4' }, states),
        ).toBe(
            'Table 4 was already closed elsewhere: its lines may be charged twice',
        );
        expect(
            warningText({ kind: 'changedAfterMerge', till: 'Till 2' }, states),
        ).toBe('Changed on Till 2 after the merge');
        expect(
            warningText({ kind: 'mergedIntoClosed', ticketId: 'gone' }, states),
        ).toBe('Merged into another ticket, which was already closed');
        expect(
            warningText({ kind: 'splitFromClosed', ticketId: 't4' }, states),
        ).toBe('Table 4 was already closed: these lines may already be paid');
    });

    it('offers to copy the lines only when they are on no open ticket', () => {
        expect(
            linesLost({
                warnings: [{ kind: 'changedAfterMerge', till: 'Till 2' }],
            }),
        ).toBe(true);
        expect(
            linesLost({
                warnings: [{ kind: 'mergedIntoClosed', ticketId: 't4' }],
            }),
        ).toBe(true);
        expect(
            linesLost({ warnings: [{ kind: 'sourceClosed', ticketId: 't4' }] }),
        ).toBe(false);
        expect(linesLost({ warnings: [] })).toBe(false);
    });
});

describe('flags in plain words (ADR 0030 part 6b)', () => {
    it('says what a stale merge means', () => {
        expect(ticketFlagText('ticket_merge_stale')).toBe(
            'It was merged from an out-of-date copy. Lines another till added since may be missing from the ticket it went into.',
        );
    });
});
