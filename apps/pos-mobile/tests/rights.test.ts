import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    approvers,
    mayApproveRefund,
    mayApproveAdjustment,
    mayApproveVoid,
    needsAdjustApproval,
    needsRefundApproval,
    mayApprove,
    needsApproval,
    rightsOf,
} from '../src/till/rights';

/*
| POS-05, POS-10, POS-12, ADR 0025: what a cashier may do alone. Mirrors
| App\Domain\Sales\CheckApprovals, which checks the same when the sale
| arrives; the limit itself is discountWithinLimit in @pos/core.
*/

const cashier = rightsOf({
    permissions: '["sales.sell","sales.discount"]',
    limits: '{"max_discount_percent":"5","refund_limit_minor":0}',
});
const manager = rightsOf({
    permissions:
        '["sales.sell","sales.discount","sales.price_override","sales.price_level","approvals.give"]',
    limits: '{"max_discount_percent":"100","refund_limit_minor":null}',
});
const usd = (minor: number) => money('USD', minor);

describe('rightsOf', () => {
    it('reads the synced role, and gives nothing for a missing or broken one', () => {
        expect(cashier.maxDiscountPercent).toBe('5');
        expect(cashier.permissions.has('sales.discount')).toBe(true);
        expect(rightsOf(undefined).permissions.size).toBe(0);
        expect(
            rightsOf({ permissions: 'nope', limits: null }).maxDiscountPercent,
        ).toBe('0');
    });
});

describe('needsApproval', () => {
    it('lets a cashier discount up to the role limit', () => {
        expect(
            needsApproval(cashier, {
                discount: { amount: usd(50), base: usd(1000) },
            }),
        ).toBe(false);
        expect(
            needsApproval(cashier, {
                discount: { amount: usd(51), base: usd(1000) },
            }),
        ).toBe(true);
    });

    it('needs approval for an override or another price level without the permission', () => {
        expect(needsApproval(cashier, { overridden: true })).toBe(true);
        expect(needsApproval(manager, { overridden: true })).toBe(false);
        expect(needsApproval(cashier, { priceLevel: true })).toBe(true);
        expect(
            needsApproval(manager, {
                priceLevel: true,
                discount: { amount: usd(1000), base: usd(1000) },
            }),
        ).toBe(false);
    });

    it('needs approval for any discount without the discount permission', () => {
        const seller = rightsOf({
            permissions: '["sales.sell"]',
            limits: '{"max_discount_percent":"50"}',
        });

        expect(
            needsApproval(seller, {
                discount: { amount: usd(1), base: usd(1000) },
            }),
        ).toBe(true);
        expect(needsApproval(seller, {})).toBe(false);
    });
});

describe('mayApprove', () => {
    it('takes someone who gives approvals, within their own limit', () => {
        const supervisor = rightsOf({
            permissions: '["approvals.give"]',
            limits: '{"max_discount_percent":"20"}',
        });

        expect(mayApprove(manager, { overridden: true })).toBe(true);
        expect(mayApprove(cashier, { overridden: true })).toBe(false);
        expect(
            mayApprove(supervisor, {
                discount: { amount: usd(200), base: usd(1000) },
            }),
        ).toBe(true);
        expect(
            mayApprove(supervisor, {
                discount: { amount: usd(201), base: usd(1000) },
            }),
        ).toBe(false);
    });
});

describe('approvers', () => {
    it('lists active staff with a PIN whose role gives approvals', () => {
        const roles = [
            { id: 'r-cashier', permissions: '["sales.sell"]', limits: '{}' },
            {
                id: 'r-manager',
                permissions: '["approvals.give"]',
                limits: '{"max_discount_percent":"100"}',
            },
        ];
        const members = [
            {
                id: 'm1',
                role_id: 'r-cashier',
                display_name: 'Chipo',
                pin_hash: 'h',
            },
            {
                id: 'm2',
                role_id: 'r-manager',
                display_name: 'Tendai',
                pin_hash: 'h',
            },
            {
                id: 'm3',
                role_id: 'r-manager',
                display_name: 'No PIN',
                pin_hash: null,
            },
        ];

        expect(approvers(members, roles).map((a) => a.id)).toEqual(['m2']);
    });
});

/*
| RET-06, EMP-05: refund limits are in the base currency; the refund is
| converted at the sale's stored rate (refundWithinLimit in @pos/core).
| Mirrors App\Domain\Sales\CheckRefund.
*/
describe('refunds and voids', () => {
    const refunder = rightsOf({
        permissions: '["sales.refund"]',
        limits: '{"max_discount_percent":"0","refund_limit_minor":1000}',
    });
    const zwg = (minor: number) => money('ZWG', minor);

    it('reads the refund limit: a whole number, null for no limit, else none at all', () => {
        expect(refunder.refundLimitMinor).toBe(1000);
        expect(manager.refundLimitMinor).toBeNull();
        expect(cashier.refundLimitMinor).toBe(0);
        expect(
            rightsOf({ permissions: '[]', limits: '{}' }).refundLimitMinor,
        ).toBe(0);
        expect(
            rightsOf({
                permissions: '[]',
                limits: '{"refund_limit_minor":"5"}',
            }).refundLimitMinor,
        ).toBe(0);
        expect(
            rightsOf({ permissions: '[]', limits: '{"refund_limit_minor":-1}' })
                .refundLimitMinor,
        ).toBe(0);
    });

    it('lets a cashier with the permission refund up to the limit at the stored rate', () => {
        expect(needsRefundApproval(refunder, usd(1000), '1', 'USD')).toBe(
            false,
        );
        expect(needsRefundApproval(refunder, usd(1001), '1', 'USD')).toBe(true);
        expect(needsRefundApproval(refunder, zwg(40000), '40', 'USD')).toBe(
            false,
        );
        expect(needsRefundApproval(refunder, zwg(40001), '40', 'USD')).toBe(
            true,
        );
        expect(needsRefundApproval(cashier, usd(1), '1', 'USD')).toBe(true);
    });

    it('lets an approver within their own limit approve a refund', () => {
        expect(mayApproveRefund(manager, usd(999999), '1', 'USD')).toBe(true);
        expect(mayApproveRefund(refunder, usd(10), '1', 'USD')).toBe(false);
        const capped = rightsOf({
            permissions: '["approvals.give"]',
            limits: '{"refund_limit_minor":500}',
        });
        expect(mayApproveRefund(capped, usd(500), '1', 'USD')).toBe(true);
        expect(mayApproveRefund(capped, usd(501), '1', 'USD')).toBe(false);
    });

    it('needs both void and approval rights to approve a void', () => {
        expect(mayApproveVoid(manager)).toBe(false);
        expect(
            mayApproveVoid(
                rightsOf({
                    permissions: '["sales.void","approvals.give"]',
                    limits: null,
                }),
            ),
        ).toBe(true);
    });
});

// ADR 0027 part 8, EMP-05: stock.adjust, or a manager's PIN.
describe('adjusting stock', () => {
    const stockManager = rightsOf({
        permissions: '["stock.adjust","approvals.give"]',
        limits: null,
    });
    const adjuster = rightsOf({
        permissions: '["stock.adjust"]',
        limits: null,
    });

    it('lets people with stock.adjust adjust alone', () => {
        expect(needsAdjustApproval(adjuster)).toBe(false);
        expect(needsAdjustApproval(cashier)).toBe(true);
    });

    it('takes approval only from people who adjust stock and give approvals', () => {
        expect(mayApproveAdjustment(stockManager)).toBe(true);
        expect(mayApproveAdjustment(adjuster)).toBe(false);
        expect(mayApproveAdjustment(manager)).toBe(false);
    });
});
