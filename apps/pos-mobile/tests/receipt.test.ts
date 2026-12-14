import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    buildReceipt,
    flagText,
    plainRate,
    type ReceiptRows,
} from '../src/receipt/receipt';

/**
 * RCP-05, ADR 0025 slice 7: the receipt view reads only what the sale
 * stored on this phone and never works an amount or a rate out again
 * (ADR 0002).
 */
const rows = (over: Partial<ReceiptRows> = {}): ReceiptRows => ({
    sale: {
        id: 's1',
        receipt_number: 'T1-000042',
        currency: 'USD',
        base_currency: 'USD',
        prices_include_tax: 1,
        subtotal_minor: 500,
        discount_minor: 50,
        cart_discount_minor: 30,
        tax_minor: 59,
        total_minor: 450,
        rounding_minor: 0,
        device_created_at: '2026-12-10T12:02:00.000Z',
        server_received_at: '2026-12-10T12:03:00.000Z',
        business_name: 'Mbare Grocers',
        store_name: 'Mbare',
        cashier_name: 'Tendai',
    },
    lines: [
        {
            name: 'Bread',
            kind: 'item',
            quantity: '2',
            unit_price_minor: 150,
            tax_category: 'standard',
            tax_rate: '15.5',
            price_includes_tax: null,
            discount_minor: 20,
            cart_discount_minor: 17,
            amount_minor: 263,
            tax_minor: 35,
            total_minor: 263,
            note: 'Sliced',
        },
        {
            name: 'Milk 2L',
            kind: 'item',
            quantity: '1',
            unit_price_minor: 200,
            tax_category: 'standard',
            tax_rate: '15.5',
            price_includes_tax: null,
            discount_minor: 0,
            cart_discount_minor: 13,
            amount_minor: 187,
            tax_minor: 24,
            total_minor: 187,
            note: null,
        },
    ],
    tenders: [
        {
            method: 'cash',
            method_name: null,
            currency: 'USD',
            amount_minor: 500,
            rate: '1',
            in_sale_currency_minor: 500,
            reference: null,
        },
    ],
    change: [
        {
            currency: 'USD',
            amount_minor: 50,
            rate: '1',
            in_sale_currency_minor: 50,
        },
    ],
    flags: [],
    ...over,
});

describe('buildReceipt', () => {
    it('shows each line as quantity times price, its own discount and its note', () => {
        const r = buildReceipt(rows());

        expect(r.lines[0]).toEqual({
            name: 'Bread',
            detail: '2 × USD 1.50',
            amount: 'USD 3.00',
            discount: 'USD -0.20',
            note: 'Sliced',
        });
        expect(r.lines[1]?.discount).toBeNull();
    });

    it('shows a quantity the server sent back ("2.000") as people write it', () => {
        const r = buildReceipt(
            rows({ lines: [{ ...rows().lines[1]!, quantity: '2.000' }] }),
        );

        expect(r.lines[0]?.detail).toBe('2 × USD 2.00');
    });

    it('gives the stored subtotal, discounts, VAT and total, without working them out again', () => {
        const r = buildReceipt(rows());

        expect(r.totals).toEqual([
            { label: 'Subtotal', value: 'USD 5.00', strong: false },
            { label: 'Discounts', value: 'USD -0.50', strong: false },
            {
                label: 'Includes VAT 15.5%',
                value: 'USD 0.59',
                strong: false,
            },
            { label: 'Total', value: 'USD 4.50', strong: true },
        ]);
    });

    it('adds VAT on top when prices exclude it, and shows rounding and what was paid', () => {
        const r = buildReceipt(
            rows({
                sale: {
                    ...rows().sale,
                    prices_include_tax: 0,
                    subtotal_minor: 1000,
                    discount_minor: 0,
                    cart_discount_minor: 0,
                    tax_minor: 155,
                    total_minor: 1155,
                    rounding_minor: -5,
                },
                lines: [
                    {
                        ...rows().lines[1]!,
                        quantity: '5',
                        cart_discount_minor: 0,
                        amount_minor: 1000,
                        tax_minor: 155,
                        total_minor: 1155,
                    },
                ],
            }),
        );

        expect(r.totals.map((x) => [x.label, x.value])).toEqual([
            ['Subtotal', 'USD 10.00'],
            ['VAT 15.5%', 'USD 1.55'],
            ['Total', 'USD 11.55'],
            ['Rounding', 'USD -0.05'],
            ['Paid', 'USD 11.50'],
        ]);
    });

    it('keeps a surcharge, always tax-inclusive, in its own VAT group', () => {
        const r = buildReceipt(
            rows({
                sale: { ...rows().sale, prices_include_tax: 0, tax_minor: 61 },
                lines: [
                    { ...rows().lines[1]!, tax_minor: 29, total_minor: 216 },
                    {
                        name: 'EcoCash extra charge',
                        kind: 'surcharge',
                        quantity: '1',
                        unit_price_minor: 20,
                        tax_category: 'standard',
                        tax_rate: '15.5',
                        price_includes_tax: 1,
                        discount_minor: 0,
                        cart_discount_minor: 0,
                        amount_minor: 20,
                        tax_minor: 3,
                        total_minor: 20,
                        note: null,
                    },
                ],
            }),
        );

        expect(r.totals.filter((x) => x.label.includes('VAT'))).toEqual([
            { label: 'VAT 15.5%', value: 'USD 0.29', strong: false },
            {
                label: 'Includes VAT 15.5%',
                value: 'USD 0.03',
                strong: false,
            },
        ]);
    });

    it('leaves out VAT groups with no tax (zero-rated, exempt or not registered)', () => {
        const r = buildReceipt(
            rows({
                sale: { ...rows().sale, tax_minor: 0 },
                lines: [
                    {
                        ...rows().lines[1]!,
                        tax_category: 'zero_rated',
                        tax_rate: '0',
                        tax_minor: 0,
                    },
                ],
            }),
        );

        expect(r.totals.some((x) => x.label.includes('VAT'))).toBe(false);
    });

    it('shows a tender in another currency with its stored rate and amount, and its reference', () => {
        const r = buildReceipt(
            rows({
                tenders: [
                    {
                        method: 'ecocash',
                        method_name: 'EcoCash',
                        currency: 'ZWG',
                        amount_minor: 11925,
                        rate: '26.500000',
                        in_sale_currency_minor: 450,
                        reference: 'MP2612.1042.A1',
                    },
                ],
                change: [],
            }),
        );

        expect(r.tenders).toEqual([
            {
                methodKey: 'ecocash',
                label: 'EcoCash',
                amount: 'ZWG 119.25',
                converted: 'USD 4.50',
                rate: '1 USD = 26.5 ZWG',
                reference: 'MP2612.1042.A1',
            },
        ]);
        expect(r.change).toEqual([]);
    });

    it('names a business own method by its name, and the change given', () => {
        const r = buildReceipt(
            rows({
                tenders: [
                    {
                        method: 'custom',
                        method_name: 'Voucher',
                        currency: 'USD',
                        amount_minor: 500,
                        rate: '1',
                        in_sale_currency_minor: 500,
                        reference: null,
                    },
                ],
            }),
        );

        expect(r.tenders[0]).toMatchObject({
            label: 'Voucher',
            converted: null,
            rate: null,
        });
        expect(r.change).toEqual(['USD 0.50']);
    });

    it('says a sale is uploading until the server has it, then uploaded', () => {
        expect(
            buildReceipt(
                rows({ sale: { ...rows().sale, server_received_at: null } }),
            ).status,
        ).toBe('uploading');
        expect(buildReceipt(rows()).status).toBe('uploaded');
    });

    it('says a flagged sale needs attention, with each reason in plain words', () => {
        const r = buildReceipt(
            rows({ flags: ['reference_missing', 'reference_missing'] }),
        );

        expect(r.status).toBe('attention');
        expect(r.flags).toEqual([flagText('reference_missing')]);
    });
});

/*
| RET-02, RET-06 (ADR 0026): refunds and a void show against the original
| sale, with their stored amounts; nothing is worked out again.
*/
describe('buildReceipt with a customer (ADR 0031)', () => {
    it('names the customer, hides all but the last four digits of the phone and shows their TIN and VAT number', () => {
        const r = buildReceipt(
            rows({
                customer: {
                    name: 'Rudo Chikwanha',
                    phone: '+263771234567',
                    tin: '2000123456',
                    vat_number: '220012345',
                },
            }),
        );

        expect(r.customer).toEqual({
            name: 'Rudo Chikwanha',
            phone: '+••••••••4567',
            taxIds: 'TIN 2000123456 · VAT 220012345',
            wallet: null,
            account: null,
        });
    });

    it('shows the store credit the customer holds now (WAL-04)', () => {
        const r = buildReceipt(
            rows({
                customer: {
                    name: 'Rudo Chikwanha',
                    phone: null,
                    tin: null,
                    vat_number: null,
                },
                wallet: 'USD 5.00 · ZWG 10.50',
            }),
        );

        expect(r.customer?.wallet).toBe('Store credit: USD 5.00 · ZWG 10.50');
    });

    it('shows what the customer owes on account, or holds in credit (CRD-01)', () => {
        const withAccount = (minor: number) =>
            buildReceipt(
                rows({
                    customer: {
                        name: 'Rudo Chikwanha',
                        phone: null,
                        tin: null,
                        vat_number: null,
                    },
                    account: money('USD', minor),
                }),
            ).customer?.account;

        expect(withAccount(2500)).toBe('Owed on account: USD 25.00');
        expect(withAccount(-500)).toBe('In credit on account: USD 5.00');
        expect(withAccount(0)).toBe('Account settled');
    });

    it('names the account flags the server sent (ADR 0033)', () => {
        expect(
            buildReceipt(rows({ flags: ['account_over_limit'] })).flags,
        ).toEqual(["Put on account over the customer's limit"]);
    });

    it('has no customer line for a walk-in, and no tax line for a customer without a TIN', () => {
        expect(buildReceipt(rows()).customer).toBeNull();
        expect(
            buildReceipt(
                rows({
                    customer: {
                        name: 'Tendai',
                        phone: null,
                        tin: null,
                        vat_number: null,
                    },
                }),
            ).customer,
        ).toEqual({
            name: 'Tendai',
            phone: '',
            taxIds: null,
            wallet: null,
            account: null,
        });
    });
});

describe('buildReceipt with refunds and a void', () => {
    const refund = {
        id: 'r1',
        receipt_number: 'T1-000043',
        total_minor: 273,
        rounding_minor: 3,
        device_created_at: '2026-12-10T13:00:00.000Z',
        cashier_name: 'Tendai',
        lines: [
            { name: 'Bread', quantity: '1.000', total_minor: 132, restock: 1 },
            { name: 'Milk 2L', quantity: '1', total_minor: 141, restock: 0 },
        ],
        payouts: [
            {
                kind: 'cash',
                method: 'cash',
                method_name: null,
                currency: 'USD',
                amount_minor: 200,
            },
            {
                kind: 'electronic',
                method: 'custom',
                method_name: 'Zipit',
                currency: 'USD',
                amount_minor: 70,
            },
            {
                kind: 'wallet',
                method: null,
                method_name: null,
                currency: 'ZWG',
                amount_minor: 300,
            },
        ],
    };

    it('lists each refund with its lines, what went back to stock and how it was paid', () => {
        const r = buildReceipt(rows({ refunds: [refund] }));

        expect(r.refunds).toEqual([
            {
                id: 'r1',
                receiptNumber: 'T1-000043',
                at: '2026-12-10T13:00:00.000Z',
                cashier: 'Tendai',
                total: 'USD 2.73',
                lines: [
                    {
                        name: 'Bread',
                        detail: '1 × refunded',
                        amount: 'USD 1.32',
                        damaged: false,
                    },
                    {
                        name: 'Milk 2L',
                        detail: '1 × refunded',
                        amount: 'USD 1.41',
                        damaged: true,
                    },
                ],
                payouts: [
                    'Cash USD 2.00',
                    'Zipit USD 0.70',
                    'Customer wallet ZWG 3.00',
                ],
                rounding: 'USD 0.03',
            },
        ]);
        expect(r.refunded).toBe('USD 2.73');
        expect(r.voided).toBeNull();
    });

    it('shows a method line that came back with the goods by its name only', () => {
        const r = buildReceipt(
            rows({
                refunds: [
                    {
                        ...refund,
                        rounding_minor: 0,
                        lines: [
                            {
                                name: 'Card fee',
                                quantity: '0',
                                total_minor: 10,
                                restock: 0,
                            },
                        ],
                    },
                ],
            }),
        );

        expect(r.refunds[0]?.lines[0]).toEqual({
            name: 'Card fee',
            detail: null,
            amount: 'USD 0.10',
            damaged: false,
        });
        expect(r.refunds[0]?.rounding).toBeNull();
    });

    it('adds up every refund, and has none without refunds', () => {
        expect(
            buildReceipt(rows({ refunds: [refund, { ...refund, id: 'r2' }] }))
                .refunded,
        ).toBe('USD 5.46');
        expect(buildReceipt(rows()).refunds).toEqual([]);
        expect(buildReceipt(rows()).refunded).toBeNull();
    });

    it('says the sale was voided, when and by whose approval', () => {
        const r = buildReceipt(
            rows({
                voided: {
                    device_created_at: '2026-12-10T12:10:00.000Z',
                    approver_name: 'Rudo',
                    reason: 'Wrong items rung up',
                },
            }),
        );

        expect(r.voided).toEqual({
            at: '2026-12-10T12:10:00.000Z',
            approver: 'Rudo',
            reason: 'Wrong items rung up',
        });
    });
});

// RET-04 (ADR 0026 part 9): both receipts of an exchange name each other.
describe('buildReceipt with an exchange', () => {
    it('names the refund behind an exchange credit on the new sale', () => {
        const r = buildReceipt(
            rows({
                tenders: [
                    {
                        method: 'exchange',
                        method_name: null,
                        currency: 'USD',
                        amount_minor: 300,
                        rate: '1',
                        in_sale_currency_minor: 300,
                        reference: null,
                        exchange_receipt: 'T1-000044',
                    },
                ],
            }),
        );

        expect(r.tenders[0]?.label).toBe('Exchange credit from T1-000044');
        expect(r.tenders[0]?.methodKey).toBe('exchange');
    });

    it('names the new sale a refund was put towards on the original sale', () => {
        const r = buildReceipt(
            rows({
                refunds: [
                    {
                        id: 'r1',
                        receipt_number: 'T1-000044',
                        total_minor: 475,
                        rounding_minor: 0,
                        device_created_at: '2026-12-14T09:00:00.000Z',
                        cashier_name: 'Tendai',
                        lines: [
                            {
                                name: 'Bread',
                                quantity: '1.000',
                                total_minor: 475,
                                restock: 1,
                            },
                        ],
                        payouts: [
                            {
                                kind: 'exchange',
                                method: null,
                                method_name: null,
                                currency: 'USD',
                                amount_minor: 300,
                                exchange_receipt: 'T1-000045',
                            },
                            {
                                kind: 'cash',
                                method: 'cash',
                                method_name: null,
                                currency: 'USD',
                                amount_minor: 175,
                            },
                        ],
                    },
                ],
            }),
        );

        expect(r.refunds[0]?.payouts).toEqual([
            'Put towards T1-000045 USD 3.00',
            'Cash USD 1.75',
        ]);
    });

    it('says why a flagged exchange needs a look', () => {
        expect(flagText('exchange_mismatch')).toBe(
            'The refund and the new sale of this exchange do not agree on the credit.',
        );
    });
});

describe('flagText', () => {
    it('gives every reason the server sends in plain words', () => {
        for (const reason of [
            'no_lines',
            'totals_mismatch',
            'conversion_mismatch',
            'rates_inconsistent',
            'unbalanced',
            'currency_not_enabled',
            'unknown_cashier',
            'duplicate_receipt_number',
            'licence_suspended',
            'approval_missing',
            'reference_missing',
            'original_missing',
            'original_arrived',
            'not_the_sale_terms',
            'over_refunded',
            'wallet_not_enabled',
            'already_voided',
            'refund_of_voided_sale',
            'void_after_refund',
            'void_outside_window',
            'customer_missing',
            // WAL-02, WAL-03 (ADR 0032).
            'wallet_without_customer',
            'wallet_overdrawn',
            'wallet_customer_erased',
            'wallet_not_returned',
        ]) {
            expect(flagText(reason)).not.toContain('_');
        }
    });

    it('still says something for a reason this app does not know yet', () => {
        expect(flagText('something_new')).toContain('something_new');
    });
});

describe('plainRate', () => {
    it('drops trailing zeros from a stored rate', () => {
        expect(plainRate('26.500000')).toBe('26.5');
        expect(plainRate('1.000000')).toBe('1');
        expect(plainRate('30')).toBe('30');
    });
});
