import { describe, expect, it } from 'vite-plus/test';
import {
    mayMessage,
    messageLogInsert,
    receiptMessage,
    sendOnWhatsApp,
    waLink,
} from '../src/messages/messages';
import type { Receipt } from '../src/receipt/receipt';
import { toUploadItems } from '../src/sync/upload-items';

/*
| NOT-01, WAL-04, ADR 0032 part 9: a receipt sent on WhatsApp from the
| till. Until a provider is chosen the till opens it in the shop's own
| WhatsApp through a wa.me link, and logs that it did (business_messages,
| no number and no text). Only to a customer with a number who agreed to
| messages (CUS-02).
*/

const receipt: Receipt = {
    lines: [
        {
            name: 'Bread',
            detail: '2 × USD 1.50',
            amount: 'USD 3.00',
            discount: null,
            note: null,
        },
    ],
    totals: [
        { label: 'Subtotal', value: 'USD 3.00', strong: false },
        { label: 'Total', value: 'USD 3.00', strong: true },
    ],
    tenders: [],
    change: [],
    status: 'uploaded',
    flags: [],
    refunds: [],
    refunded: null,
    voided: null,
    customer: {
        name: 'Rudo Chikwanha',
        phone: '+••••••••3456',
        taxIds: null,
        wallet: 'Store credit: USD 5.00',
        account: null,
    },
};

describe('receiptMessage', () => {
    it('greets the customer and lists the lines, the total and their store credit', () => {
        expect(
            receiptMessage(receipt, {
                business: 'Mbare Hardware',
                receiptNumber: 'MBR1-POS1-000001',
            }),
        ).toBe(
            [
                'Hello Rudo Chikwanha. Your receipt MBR1-POS1-000001 from Mbare Hardware:',
                'Bread 2 × USD 1.50 USD 3.00',
                'Total USD 3.00',
                'Store credit: USD 5.00',
            ].join('\n'),
        );
    });

    it('adds what the customer owes on account (CRD-01)', () => {
        const text = receiptMessage(
            {
                ...receipt,
                customer: {
                    ...receipt.customer!,
                    account: 'Owed on account: USD 25.00',
                },
            },
            { business: 'Mbare Hardware', receiptNumber: 'R1' },
        );

        expect(text.split('\n').slice(-2)).toEqual([
            'Store credit: USD 5.00',
            'Owed on account: USD 25.00',
        ]);
    });

    it('leaves the store credit out when there is none', () => {
        const text = receiptMessage(
            { ...receipt, customer: { ...receipt.customer!, wallet: null } },
            { business: 'Mbare Hardware', receiptNumber: 'R1' },
        );

        expect(text).not.toContain('Store credit');
    });
});

describe('waLink', () => {
    it('opens the number with the text typed in', () => {
        expect(waLink('+263772123456', 'Hi & bye')).toBe(
            'https://wa.me/263772123456?text=Hi%20%26%20bye',
        );
    });
});

describe('mayMessage', () => {
    it('needs a number and consent to messages', () => {
        expect(
            mayMessage({ phone: '+263772123456', consents_messages: 1 }),
        ).toBe(true);
        expect(
            mayMessage({ phone: '+263772123456', consents_messages: 0 }),
        ).toBe(false);
        expect(mayMessage({ phone: null, consents_messages: 1 })).toBe(false);
        expect(mayMessage(undefined)).toBe(false);
    });
});

describe('uploading the log', () => {
    it('sends a message row with the time it was opened', () => {
        const [item] = toUploadItems([
            {
                op: 'PUT' as never,
                table: 'business_messages',
                id: 'm1',
                opData: {
                    customer_id: 'c1',
                    kind: 'receipt',
                    channel: 'wa_link',
                    occurred_at: '2026-12-14T07:30:00.000Z',
                },
                clientId: 3,
            },
        ]);

        expect(item?.device_ts).toBe('2026-12-14T07:30:00.000Z');
        expect(item?.table).toBe('business_messages');
    });
});

describe('messageLogInsert', () => {
    it('builds the insert-only log row, with no number and no text', () => {
        const insert = messageLogInsert(
            'biz-1',
            {
                customerId: 'cust-1',
                kind: 'receipt',
                saleId: 'sale-1',
                membershipId: 'mem-1',
            },
            { id: 'msg-1', at: '2026-12-14T10:00:00.000Z' },
        );

        expect(insert.sql).toMatch(
            /^INSERT INTO business_messages \(id, business_id, customer_id, kind, channel, sale_id,\s+membership_id, occurred_at\)/,
        );
        expect(insert.sql).toContain("VALUES (?, ?, ?, ?, 'wa_link', ?, ?, ?)");
        expect(insert.params).toEqual([
            'msg-1',
            'biz-1',
            'cust-1',
            'receipt',
            'sale-1',
            'mem-1',
            '2026-12-14T10:00:00.000Z',
        ]);
    });
});

describe('sendOnWhatsApp', () => {
    it('opens WhatsApp, then logs', async () => {
        const calls: string[] = [];

        await expect(
            sendOnWhatsApp(
                async () => {
                    calls.push('open');
                },
                async () => {
                    calls.push('log');
                },
            ),
        ).resolves.toBe('sent');
        expect(calls).toEqual(['open', 'log']);
    });

    it('logs nothing when WhatsApp cannot be opened', async () => {
        let logged = false;

        await expect(
            sendOnWhatsApp(
                () => Promise.reject(new Error('no WhatsApp')),
                async () => {
                    logged = true;
                },
            ),
        ).resolves.toBe('not_opened');
        expect(logged).toBe(false);
    });

    it('reports a failed log without rejecting', async () => {
        await expect(
            sendOnWhatsApp(
                async () => {},
                () => Promise.reject(new Error('disk full')),
            ),
        ).resolves.toBe('not_logged');
    });
});
