import { OPEN_SHIFT_ID } from './shifts/sql';

/**
 * The sales row a till writes (ADR 0012), as SQL and parameters, so the
 * columns and their values are tested on Node. The credit book (CRD-02,
 * ADR 0033) adds the manager who approved going over the customer's limit.
 * ADR 0034: the sale takes the till's open shift in the same insert (null
 * without one; the server then flags it no_shift while shifts are on).
 */
export type SaleRowValues = {
    id: string;
    businessId: string;
    storeId: string;
    deviceId: string;
    cashierMembershipId: string;
    receiptNumber: string;
    currency: string;
    baseCurrency: string;
    rate: string;
    pricesIncludeTax: boolean;
    subtotalMinor: number;
    discountMinor: number;
    cartDiscountMinor: number;
    taxMinor: number;
    totalMinor: number;
    roundingMinor: number;
    at: string;
    priceLevelId: string | null;
    priceLevelApprovedBy: string | null;
    cartDiscountApprovedBy: string | null;
    customerId: string | null;
    creditApprovedBy: string | null;
};

export function saleInsert(v: SaleRowValues): {
    sql: string;
    params: (string | number | null)[];
} {
    const row: [string, string | number | null][] = [
        ['id', v.id],
        ['business_id', v.businessId],
        ['store_id', v.storeId],
        ['device_id', v.deviceId],
        ['cashier_membership_id', v.cashierMembershipId],
        ['receipt_number', v.receiptNumber],
        ['currency', v.currency],
        ['base_currency', v.baseCurrency],
        ['rate', v.rate],
        ['prices_include_tax', v.pricesIncludeTax ? 1 : 0],
        ['subtotal_minor', v.subtotalMinor],
        ['discount_minor', v.discountMinor],
        ['cart_discount_minor', v.cartDiscountMinor],
        ['tax_minor', v.taxMinor],
        ['total_minor', v.totalMinor],
        ['rounding_minor', v.roundingMinor],
        ['device_created_at', v.at],
        ['price_level_id', v.priceLevelId],
        ['price_level_approved_by_membership_id', v.priceLevelApprovedBy],
        ['cart_discount_approved_by_membership_id', v.cartDiscountApprovedBy],
        ['customer_id', v.customerId],
        ['credit_approved_by_membership_id', v.creditApprovedBy],
        // The device id is the subquery's parameter.
        ['shift_id', v.deviceId],
    ];

    return {
        sql: `INSERT INTO sales (${row.map(([column]) => column).join(', ')})
         VALUES (${row.map(([column]) => (column === 'shift_id' ? OPEN_SHIFT_ID : '?')).join(', ')})`,
        params: row.map(([, value]) => value),
    };
}
