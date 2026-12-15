import { ExchangeRates, money, RefundRefused } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    hararDay,
    nudge,
    payBack,
    planRefund,
    refundable,
    refundRates,
    voidBlock,
    voidPayback,
    walletBack,
    type RefundSaleLine,
} from '../src/refund/refund';

/*
| RET-02, RET-03, RET-06 (ADR 0026): what the till works out before it
| writes a refund or a void. The money itself is @pos/core's (refundLines,
| Payout), which pass the same test vectors as the server.
*/

const usd = (minor: number) => money('USD', minor);

const lines: RefundSaleLine[] = [
    {
        id: 'bread',
        kind: 'item',
        name: 'Bread',
        item_id: 'v-bread',
        quantity: '2.000',
        total_minor: 950,
        tax_minor: 127,
    },
    {
        id: 'milk',
        kind: 'custom',
        name: 'Milk',
        item_id: null,
        quantity: '1.5',
        total_minor: 300,
        tax_minor: 0,
    },
    {
        id: 'fee',
        kind: 'surcharge',
        name: 'Card fee',
        item_id: null,
        quantity: '1',
        total_minor: 25,
        tax_minor: 3,
    },
];

describe('refundable', () => {
    it('lists the goods with what is left to refund, never the method lines', () => {
        expect(
            refundable(lines, [
                { sale_line_id: 'bread', quantity: '1.000' },
                { sale_line_id: 'milk', quantity: '0.5' },
                { sale_line_id: 'milk', quantity: '1' },
            ]),
        ).toEqual([
            { id: 'bread', name: 'Bread', sold: '2', refunded: '1', left: '1' },
            {
                id: 'milk',
                name: 'Milk',
                sold: '1.5',
                refunded: '1.5',
                left: '0',
            },
        ]);
    });

    it('never shows less than nothing left, even if two phones over-refunded', () => {
        expect(
            refundable(lines, [
                { sale_line_id: 'bread', quantity: '2' },
                { sale_line_id: 'bread', quantity: '1' },
            ])[0]?.left,
        ).toBe('0');
    });
});

describe('nudge', () => {
    it('steps a picked quantity by one, never below zero or above what is left', () => {
        expect(nudge('0', '2', 1)).toBe('1');
        expect(nudge('2', '2', 1)).toBe('2');
        expect(nudge('0', '0.5', 1)).toBe('0.5');
        expect(nudge('0.5', '0.5', -1)).toBe('0');
        expect(nudge('1.25', '3', -1)).toBe('0.25');
    });
});

describe('planRefund', () => {
    it('shares the line and the surcharge by what is refunded, from the kernel', () => {
        const plan = planRefund('USD', lines, [], { bread: '1' });

        expect(plan.total).toEqual(usd(475 + 10));
        expect(plan.lines.map((l) => [l.id, l.total.minor])).toEqual([
            ['bread', 475],
            ['fee', 10],
        ]);
    });

    it('counts what was refunded before, so parts add up to the line', () => {
        const plan = planRefund(
            'USD',
            lines,
            [{ sale_line_id: 'bread', quantity: '1' }],
            { bread: '1' },
        );

        expect(plan.lines.find((l) => l.id === 'bread')?.total).toEqual(
            usd(475),
        );
    });

    it('leaves out lines picked at zero and refuses more than is left', () => {
        expect(
            planRefund('USD', lines, [], { bread: '1', milk: '0' }).lines.map(
                (l) => l.id,
            ),
        ).toEqual(['bread', 'fee']);
        expect(() =>
            planRefund(
                'USD',
                lines,
                [{ sale_line_id: 'bread', quantity: '2' }],
                { bread: '1' },
            ),
        ).toThrow(RefundRefused);
        expect(() => planRefund('USD', lines, [], { bread: '0' })).toThrow(
            RefundRefused,
        );
    });
});

describe('refundRates', () => {
    const today = ExchangeRates.of('USD', { USD: '1', ZWG: '45', ZAR: '18' });

    it("uses the sale's stored rates, and today's only for a currency it did not use", () => {
        const rates = refundRates(
            { currency: 'USD', base_currency: 'USD', rate: '1' },
            [
                { currency: 'USD', rate: '1.000000' },
                { currency: 'ZWG', rate: '40.000000' },
            ],
            today,
        );

        expect(rates.rateText('ZWG')).toBe('40.000000');
        expect(rates.rateText('ZAR')).toBe('18');
    });
});

describe('payBack', () => {
    const rates = ExchangeRates.of('USD', { USD: '1', ZWG: '40' });
    const cash = { USD: 100, ZWG: 100 };

    it('pays in cash and electronic until nothing is owed', () => {
        const state = payBack(usd(950), rates, cash, 'up', [
            { kind: 'cash', method: 'cash', amount: usd(900) },
            { kind: 'electronic', method: 'ecocash', amount: usd(50) },
        ]);

        expect(state.problem).toBeNull();
        expect(state.outstanding).toEqual(usd(0));
        expect(state.rounding).toEqual(usd(0));
        expect(state.parts).toHaveLength(2);
    });

    it('suggests what is owed in another currency at the stored rate', () => {
        const state = payBack(usd(950), rates, cash, 'up', [
            { kind: 'cash', method: 'cash', amount: usd(900) },
        ]);

        expect(state.rounding).toBeNull();
        expect(state.suggest('ZWG')).toEqual(money('ZWG', 2000));
    });

    it('suggests an electronic payout that never exceeds what is owed', () => {
        const odd = ExchangeRates.of('USD', { USD: '1', ZWG: '26.5' });
        const state = payBack(usd(101), odd, cash, 'up', []);

        // 101 × 26.5 = 2676.5: cash rounds up to the coin, electronic down.
        expect(state.suggest('ZWG')).toEqual(money('ZWG', 2700));
        expect(state.suggestFor('electronic', 'ZWG')).toEqual(
            money('ZWG', 2676),
        );
        expect(state.suggestFor('cash', 'ZWG')).toEqual(money('ZWG', 2700));
        expect(
            payBack(usd(101), odd, cash, 'up', [
                {
                    kind: 'electronic',
                    method: 'ecocash',
                    amount: state.suggestFor('electronic', 'ZWG'),
                },
            ]).problem,
        ).toBeNull();
    });

    it('stops at a payout the kernel refuses and says why', () => {
        const state = payBack(usd(950), rates, cash, 'up', [
            { kind: 'cash', method: 'cash', amount: usd(950) },
        ]);

        expect(state.parts).toHaveLength(0);
        expect(state.problem).not.toBeNull();
    });
});

describe('voidBlock', () => {
    const sale = {
        device_id: 'd1',
        device_created_at: '2026-12-10T21:30:00.000Z',
    };
    const at = (iso: string) => ({
        deviceId: 'd1',
        now: new Date(iso),
        voided: false,
        refunded: false,
    });

    it('allows a void on the same till on the same Harare day', () => {
        expect(voidBlock(sale, at('2026-12-10T21:59:00.000Z'))).toBeNull();
    });

    it("with shifts, allows a void only in the sale's own open shift, past midnight too (ADR 0034)", () => {
        const late = {
            ...at('2026-12-11T01:00:00.000Z'),
            saleShiftId: 'shift-1',
            openShiftId: 'shift-1',
        };

        expect(voidBlock(sale, late)).toBeNull();
        expect(voidBlock(sale, { ...late, openShiftId: 'shift-2' })).toBe(
            'other_shift',
        );
        expect(voidBlock(sale, { ...late, openShiftId: null })).toBe(
            'other_shift',
        );
        // A sale from before shifts keeps the same-day rule.
        expect(voidBlock(sale, { ...late, saleShiftId: null })).toBe(
            'other_day',
        );
    });

    it('refuses after midnight in Harare, on another till, twice, or after a refund', () => {
        expect(voidBlock(sale, at('2026-12-10T22:00:00.000Z'))).toBe(
            'other_day',
        );
        expect(
            voidBlock(sale, { ...at('2026-12-10T21:40:00Z'), deviceId: 'd2' }),
        ).toBe('other_device');
        expect(
            voidBlock(sale, { ...at('2026-12-10T21:40:00Z'), voided: true }),
        ).toBe('voided');
        expect(
            voidBlock(sale, { ...at('2026-12-10T21:40:00Z'), refunded: true }),
        ).toBe('refunded');
    });

    it('counts days in Harare time (UTC+2, no daylight saving)', () => {
        expect(hararDay('2026-12-10T21:59:59.000Z')).toBe('2026-12-10');
        expect(hararDay('2026-12-10T22:00:00.000Z')).toBe('2026-12-11');
    });
});

describe('voidPayback', () => {
    it('gives back the net cash per currency and each electronic payment', () => {
        expect(
            voidPayback(
                [
                    {
                        kind: 'cash',
                        method: 'cash',
                        method_name: null,
                        currency: 'USD',
                        amount_minor: 1000,
                    },
                    {
                        kind: 'electronic',
                        method: 'ecocash',
                        method_name: null,
                        currency: 'USD',
                        amount_minor: 200,
                    },
                ],
                [
                    { kind: 'cash', currency: 'ZWG', amount_minor: 2000 },
                    { kind: 'cash', currency: 'USD', amount_minor: 0 },
                ],
            ),
        ).toEqual({
            cash: [usd(1000), money('ZWG', -2000)],
            electronic: [
                { method: 'ecocash', method_name: null, amount: usd(200) },
            ],
        });
    });
});

describe('walletBack', () => {
    const usd = (minor: number) => money('USD', minor);
    const tenders = [
        { kind: 'wallet', in_sale_currency_minor: 300 },
        { kind: 'cash', in_sale_currency_minor: 700 },
    ];

    it('puts the part paid from the wallet back first (WAL-03)', () => {
        expect(walletBack(usd(500), tenders, [])).toEqual(usd(300));
        expect(walletBack(usd(200), tenders, [])).toEqual(usd(200));
    });

    it('takes off what earlier refunds already put back', () => {
        const prior = [
            { kind: 'wallet', in_sale_currency_minor: 200 },
            { kind: 'cash', in_sale_currency_minor: 900 },
        ];

        expect(walletBack(usd(500), tenders, prior)).toEqual(usd(100));
        expect(
            walletBack(usd(500), tenders, [
                { kind: 'wallet', in_sale_currency_minor: 300 },
            ]),
        ).toEqual(usd(0));
    });

    it('is nothing for a sale the wallet did not pay', () => {
        expect(
            walletBack(
                usd(500),
                [{ kind: 'cash', in_sale_currency_minor: 1000 }],
                [],
            ),
        ).toEqual(usd(0));
    });
});
