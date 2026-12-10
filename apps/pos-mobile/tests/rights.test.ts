import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    approvers,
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
