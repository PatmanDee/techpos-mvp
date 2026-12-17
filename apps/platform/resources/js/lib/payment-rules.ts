/**
 * Display helpers for payment rules (CUR-09, PAY-12, ADR 0019). Percentages
 * and amounts arrive as decimal strings ("2.5", "0.10"), never floats, and
 * are shown as typed: nothing is calculated here.
 */

export type PaymentMethodItem = {
    id: string;
    key: string | null;
    name: string;
    kind: 'cash' | 'electronic' | 'account' | 'wallet';
    enabled: boolean;
    currencies: string[];
    needs_reference: boolean;
    /** ADR 0036: its payments are listed under Payment checks. */
    checked: boolean;
    takes_reference: boolean;
    gives_change: boolean;
    has_fees: boolean;
    archived: boolean;
};

export type PriceRule = {
    currency: string;
    type: 'surcharge' | 'discount';
    percent: string;
    fixed: string;
};

export type FeeRule = {
    currency: string;
    percent: string;
    fixed: string;
    business_bears_imtt: boolean;
};

const isZero = (amount: string): boolean => /^0+(\.0+)?$/.test(amount);

/** "3%", "2% + 0.10", "0.10", or null when the rule is nothing. */
export function ruleValue(percent: string, fixed: string): string | null {
    const parts = [
        ...(isZero(percent) ? [] : [`${percent}%`]),
        ...(isZero(fixed) ? [] : [fixed]),
    ];

    return parts.length === 0 ? null : parts.join(' + ');
}
