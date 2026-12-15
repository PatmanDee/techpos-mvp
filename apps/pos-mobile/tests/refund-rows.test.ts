import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import { refundInsert } from '../src/refund/rows';
import type { RefundInput } from '../src/refund/save';

/*
| RET-02, WAL-03 (ADR 0026, ADR 0032 part 3): the refund row the till
| writes. When the sale had no customer, a refund to the wallet names the
| customer chosen on the till (refunds.customer_id); otherwise it is null
| and the server uses the sale's customer.
*/

const usd = (minor: number) => money('USD', minor);

function input(customerId?: string | null): RefundInput {
    return {
        sale: {
            id: 'sale-1',
            currency: 'USD',
            base_currency: 'USD',
            rate: '1',
        },
        lines: [],
        plan: { lines: [], total: usd(500), tax: usd(65) },
        damaged: new Set(),
        payouts: [],
        rounding: usd(0),
        approvedBy: 'mgr-1',
        reason: 'Wrong size',
        ...(customerId === undefined ? {} : { customerId }),
    };
}

const device = { business_id: 'biz-1', store_id: 'shop-1', id: 'dev-1' };
const ids = {
    refundId: 'ref-1',
    receiptNumber: 'R-1',
    at: '2026-12-14T10:00:00.000Z',
};

describe('refundInsert', () => {
    it('names the customer chosen for the wallet', () => {
        const insert = refundInsert(device, 'cash-1', input('cust-9'), ids);

        expect(insert.sql).toMatch(
            /reason, customer_id, device_created_at, shift_id\)/,
        );
        expect(insert.params).toEqual([
            'ref-1',
            'biz-1',
            'shop-1',
            'dev-1',
            'sale-1',
            'cash-1',
            'mgr-1',
            'R-1',
            'USD',
            'USD',
            '1',
            500,
            65,
            0,
            'Wrong size',
            'cust-9',
            '2026-12-14T10:00:00.000Z',
            // ADR 0034: the device id finds the till's open shift.
            'dev-1',
        ]);
    });

    it('leaves the customer null when none was chosen', () => {
        expect(
            refundInsert(device, 'cash-1', input(), ids).params[15],
        ).toBeNull();
        expect(
            refundInsert(device, 'cash-1', input(null), ids).params[15],
        ).toBeNull();
    });

    it('has one placeholder per parameter', () => {
        const insert = refundInsert(device, 'cash-1', input(), ids);

        expect(insert.sql.match(/\?/g)).toHaveLength(insert.params.length);
    });
});
