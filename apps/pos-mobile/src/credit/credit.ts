import {
    compare,
    creditAvailable,
    creditBalance,
    creditExceeds,
    money,
    plus,
    sum,
    type Money,
} from '@pos/core';

/**
 * The credit book on the till (CRD-01 to CRD-03, ADR 0033, ADR 0025 slice
 * 16): what a customer owes in their one account currency is the balance
 * the server last summed plus what this till did that the server has not
 * stored yet. PowerSync applies a download only once the server has this
 * till's uploads, so nothing counts twice. The till puts no more than the
 * limit allows on the account without a manager's PIN; another till doing
 * the same offline is the server's to flag (account_over_limit). Pure, so
 * tested on Node.
 */

/** The credit columns of a synced customer. */
export type AccountTermsRow = {
    credit_enabled: number | null;
    credit_currency: string | null;
    credit_limit_minor: number | null;
    credit_terms_days: number | null;
};

/** A balance as synced from account_balances. */
export type AccountBalanceRow = { currency: string; balance_minor: number };

/** An account row this till wrote that the server has not stored yet. */
export type AccountPendingRow = {
    sign: 'charge' | 'credit';
    currency: string;
    amount_minor: number;
};

export type TillAccount = {
    /** Credit is on: the customer may buy on account. */
    on: boolean;
    currency: string;
    limit: Money;
    /** What they owe as far as this till knows; below zero when in credit. */
    balance: Money;
    /** What may still go on the account without a manager: never below zero. */
    available: Money;
    overLimit: boolean;
    termsDays: number | null;
};

/**
 * This till's waiting account rows for a customer and anyone the server
 * merged them into (pass the id twice when there is no merge): account
 * tenders of its sales, account payouts of its refunds (to the customer on
 * the refund, else the sale's), the account tenders of sales it voided
 * and the payments it took (CRD-03, ADR 0034), until their server copy
 * comes back with a created_at and no customer. The till offers Account in
 * the account currency only, and converts a payment into it, so these are
 * in it. Eight parameters: [id, survivor] four times.
 */
export const ACCOUNT_PENDING = `
SELECT 'charge' AS sign, t.currency, t.amount_minor
  FROM sale_tenders t JOIN sales s ON s.id = t.sale_id
 WHERE s.server_received_at IS NULL AND t.kind = 'account' AND s.customer_id IN (?, ?)
UNION ALL
SELECT 'credit', p.currency, p.amount_minor
  FROM refund_payouts p JOIN refunds r ON r.id = p.refund_id LEFT JOIN sales s ON s.id = r.sale_id
 WHERE r.server_received_at IS NULL AND p.kind = 'account' AND COALESCE(r.customer_id, s.customer_id) IN (?, ?)
UNION ALL
SELECT 'credit', t.currency, t.amount_minor
  FROM sale_voids v JOIN sales s ON s.id = v.sale_id JOIN sale_tenders t ON t.sale_id = s.id
 WHERE v.server_received_at IS NULL AND t.kind = 'account' AND s.customer_id IN (?, ?)
UNION ALL
SELECT 'credit', a.account_currency, a.account_minor
  FROM account_payments a
 WHERE a.created_at IS NULL AND a.customer_id IN (?, ?)
`;

/** The eight parameters of ACCOUNT_PENDING. */
export function accountPendingParams(
    customerId: string,
    survivorId: string,
): string[] {
    return Array.from({ length: 4 }, () => [customerId, survivorId]).flat();
}

/** The customer's account as this till knows it; null when credit was never set up. */
export function tillAccount(
    terms: AccountTermsRow | null,
    synced: readonly AccountBalanceRow[],
    pending: readonly AccountPendingRow[],
): TillAccount | null {
    const currency = terms?.credit_currency ?? null;

    if (terms === null || currency === null) {
        return null;
    }

    const base = sum(
        currency,
        synced
            .filter((row) => row.currency === currency)
            .map((row) => money(currency, row.balance_minor)),
    );
    const waiting = pending
        .filter((row) => row.currency === currency)
        .map((row) =>
            money(
                currency,
                row.sign === 'charge' ? row.amount_minor : -row.amount_minor,
            ),
        );
    const balance = creditBalance(currency, [base, ...waiting]);
    const limit = money(currency, terms.credit_limit_minor ?? 0);

    return {
        on: terms.credit_enabled === 1,
        currency,
        limit,
        balance,
        available: creditAvailable(limit, base, waiting),
        overLimit: creditExceeds(balance, limit),
        termsDays: terms.credit_terms_days,
    };
}

/**
 * CRD-02: whether a cashier may put this amount on the account alone,
 * counting the account tenders already on the sale, or a manager must
 * approve going over the limit.
 */
export function accountCheck(
    account: TillAccount,
    already: Money,
    amount: Money,
): 'ok' | 'over_limit' {
    return compare(plus(already, amount), account.available) > 0
        ? 'over_limit'
        : 'ok';
}
