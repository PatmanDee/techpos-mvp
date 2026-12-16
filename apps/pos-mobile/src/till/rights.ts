import {
    discountWithinLimit,
    money,
    refundWithinLimit,
    type Money,
} from '@pos/core';

/**
 * What a person may do at the till (POS-05, POS-10, POS-12, EMP-05, ADR
 * 0025), from the synced role. Mirrors App\Domain\Sales\CheckApprovals,
 * which checks the same when the sale arrives. Pure, so tested on Node.
 */
export type RoleRow = { permissions: string | null; limits: string | null };

export type Rights = {
    permissions: ReadonlySet<string>;
    /** Decimal string, e.g. "5". */
    maxDiscountPercent: string;
    /**
     * EMP-05: the most this person may refund, in base-currency minor
     * units; null for no limit. A missing or broken value allows nothing.
     */
    refundLimitMinor: number | null;
};

/** What a change at the till asks for; leave out what does not apply. */
export type Change = {
    /** A price override (POS-10). */
    overridden?: boolean;
    /** A discount and what it applies to (the line, or the cart's items). */
    discount?: { amount: Money; base: Money };
    /** A price level other than Retail (POS-12). */
    priceLevel?: boolean;
};

const PERCENT = /^\d{1,3}(\.\d{1,4})?$/;

export function rightsOf(row: RoleRow | undefined): Rights {
    return {
        permissions: new Set(parseList(row?.permissions ?? null)),
        maxDiscountPercent: parseMax(row?.limits ?? null),
        refundLimitMinor: parseRefundLimit(row?.limits ?? null),
    };
}

/**
 * RET-06, EMP-05: whether a refund needs a manager's PIN. The cashier may
 * refund alone with the refund permission and a limit that covers the
 * refund at the sale's stored rate. Mirrors App\Domain\Sales\CheckRefund.
 */
export function needsRefundApproval(
    rights: Rights,
    refund: Money,
    rate: string,
    base: string,
): boolean {
    return !(
        rights.permissions.has('sales.refund') &&
        withinRefundLimit(rights, refund, rate, base)
    );
}

/** Whether a person may approve the refund: they give approvals, within their own limit. */
export function mayApproveRefund(
    rights: Rights,
    refund: Money,
    rate: string,
    base: string,
): boolean {
    return (
        rights.permissions.has('approvals.give') &&
        withinRefundLimit(rights, refund, rate, base)
    );
}

/** RET-06: a void always needs a PIN from someone who may void and give approvals. */
export function mayApproveVoid(rights: Rights): boolean {
    return (
        rights.permissions.has('sales.void') &&
        rights.permissions.has('approvals.give')
    );
}

function withinRefundLimit(
    rights: Rights,
    refund: Money,
    rate: string,
    base: string,
): boolean {
    try {
        return refundWithinLimit(
            refund,
            rate,
            rights.refundLimitMinor === null
                ? null
                : money(base, rights.refundLimitMinor),
        );
    } catch {
        return false;
    }
}

/**
 * EMP-05, ADR 0027 part 8: adjusting stock on the till needs stock.adjust,
 * or a PIN from someone who adjusts stock and gives approvals. Mirrors
 * App\Domain\Stock\Actions\AdjustStock::fromTill.
 */
export function needsAdjustApproval(rights: Rights): boolean {
    return !rights.permissions.has('stock.adjust');
}

export function mayApproveAdjustment(rights: Rights): boolean {
    return (
        rights.permissions.has('stock.adjust') &&
        rights.permissions.has('approvals.give')
    );
}

/** Whether the cashier needs a manager's PIN for this change. */
/**
 * CNT-02, ADR 0029 part 4b: counting on the till needs stock.count. There
 * is no manager's PIN for it: a PIN per scan would be no check at all, so
 * the Count tab stays hidden from people without it.
 */
export function mayCount(rights: Rights): boolean {
    return rights.permissions.has('stock.count');
}

/**
 * CNT-04: people who may adjust stock see levels during a blind count, as
 * they see differences in review; others do not, on the till.
 */
export function seesBlindLevels(rights: Rights): boolean {
    return rights.permissions.has('stock.adjust');
}

export function needsApproval(rights: Rights, change: Change): boolean {
    if (
        change.overridden === true &&
        !rights.permissions.has('sales.price_override')
    ) {
        return true;
    }

    if (
        change.priceLevel === true &&
        !rights.permissions.has('sales.price_level')
    ) {
        return true;
    }

    const discount = change.discount;

    return (
        discount !== undefined &&
        discount.amount.minor > 0 &&
        !(
            rights.permissions.has('sales.discount') &&
            discountWithinLimit(
                discount.amount,
                discount.base,
                rights.maxDiscountPercent,
            )
        )
    );
}

/** Whether a person may approve the change: they give approvals, within their own limit. */
export function mayApprove(rights: Rights, change: Change): boolean {
    if (!rights.permissions.has('approvals.give')) {
        return false;
    }

    const discount = change.discount;

    return (
        discount === undefined ||
        discount.amount.minor === 0 ||
        discountWithinLimit(
            discount.amount,
            discount.base,
            rights.maxDiscountPercent,
        )
    );
}

/** CRD-02, ADR 0033: the role may put a sale on a customer's account. */
export function maySellOnAccount(rights: Rights): boolean {
    return rights.permissions.has('credit.sell');
}

/**
 * CRD-02, ADR 0033: may approve a sale on account beyond the customer's
 * limit with their PIN. The server checks the same permission.
 */
export function mayApproveCreditLimit(rights: Rights): boolean {
    return (
        rights.permissions.has('approvals.give') &&
        rights.permissions.has('credit.override')
    );
}

export type Approver = {
    id: string;
    name: string;
    pinHash: string;
    rights: Rights;
};

type StaffRow = {
    id: string;
    role_id: string | null;
    display_name: string | null;
    pin_hash: string | null;
};

type StaffRole = { id: string } & RoleRow;

/** Active staff with a PIN whose role gives approvals, by name. */
export function approvers(
    members: readonly StaffRow[],
    roles: readonly StaffRole[],
): Approver[] {
    return staffWith('approvals.give', members, roles);
}

/** DEV-02: who may sign this till out; the server checks the same right. */
export function deviceManagers(
    members: readonly StaffRow[],
    roles: readonly StaffRole[],
): Approver[] {
    return staffWith('devices.manage', members, roles);
}

function staffWith(
    permission: string,
    members: readonly StaffRow[],
    roles: readonly StaffRole[],
): Approver[] {
    const byId = new Map(roles.map((role) => [role.id, rightsOf(role)]));

    return members.flatMap((member) => {
        const rights = byId.get(member.role_id ?? '');

        return member.pin_hash === null ||
            rights === undefined ||
            !rights.permissions.has(permission)
            ? []
            : [
                  {
                      id: member.id,
                      name: member.display_name ?? '?',
                      pinHash: member.pin_hash,
                      rights,
                  },
              ];
    });
}

function parseList(json: string | null): string[] {
    try {
        const value: unknown = JSON.parse(json ?? '[]');

        return Array.isArray(value)
            ? value.filter((v): v is string => typeof v === 'string')
            : [];
    } catch {
        return [];
    }
}

function limitsOf(json: string | null): Record<string, unknown> {
    try {
        const value: unknown = JSON.parse(json ?? '{}');

        return typeof value === 'object' && value !== null
            ? (value as Record<string, unknown>)
            : {};
    } catch {
        return {};
    }
}

function parseRefundLimit(json: string | null): number | null {
    const limits = limitsOf(json);

    if (!('refund_limit_minor' in limits)) {
        return 0;
    }

    const limit = limits.refund_limit_minor;

    if (limit === null) {
        return null;
    }

    return typeof limit === 'number' &&
        Number.isSafeInteger(limit) &&
        limit >= 0
        ? limit
        : 0;
}

function parseMax(json: string | null): string {
    try {
        const value: unknown = JSON.parse(json ?? '{}');
        const max =
            typeof value === 'object' && value !== null
                ? (value as Record<string, unknown>).max_discount_percent
                : undefined;

        return typeof max === 'string' && PERCENT.test(max) ? max : '0';
    } catch {
        return '0';
    }
}
