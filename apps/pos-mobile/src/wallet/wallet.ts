import {
    format,
    money,
    walletBalances,
    walletSpendable,
    zero,
    type Money,
} from '@pos/core';

/**
 * Store credit on the till (WAL-01, ADR 0032, ADR 0025 slice 15): the
 * balance the server last summed for each currency, plus what this till
 * did that the server has not stored yet. PowerSync applies a download only
 * once the server has this till's uploads, so nothing counts twice. The
 * till spends no more than that (walletSpendable); another till spending
 * the same credit offline is the server's to flag (wallet_overdrawn). Pure,
 * so tested on Node.
 */

/** A balance as synced from wallet_balances. */
export type WalletBalanceRow = {
    currency: string;
    balance_minor: number;
};

/** A wallet credit or debit this till wrote that the server has not stored yet. */
export type WalletPendingRow = {
    sign: 'credit' | 'debit';
    currency: string;
    amount_minor: number;
};

export type TillWalletBalance = {
    currency: string;
    /** What the customer holds as far as this till knows; below zero when overdrawn. */
    balance: Money;
    /** What may be spent from it now: never below zero. */
    spendable: Money;
};

/**
 * This till's waiting wallet rows for a customer, and anyone the server
 * merged them into (pass the id twice when there is no merge): wallet
 * change and wallet tenders of its sales, wallet payouts of its refunds
 * (to the customer named on the refund, else the sale's), and the reverse
 * of a sale's wallet rows for its voids. Ten parameters: [id, survivor]
 * five times.
 */
export const WALLET_PENDING = `
SELECT 'credit' AS sign, p.currency, p.amount_minor
  FROM sale_change_parts p JOIN sales s ON s.id = p.sale_id
 WHERE s.server_received_at IS NULL AND p.kind = 'wallet' AND s.customer_id IN (?, ?)
UNION ALL
SELECT 'debit', t.currency, t.amount_minor
  FROM sale_tenders t JOIN sales s ON s.id = t.sale_id
 WHERE s.server_received_at IS NULL AND t.kind = 'wallet' AND s.customer_id IN (?, ?)
UNION ALL
SELECT 'credit', p.currency, p.amount_minor
  FROM refund_payouts p JOIN refunds r ON r.id = p.refund_id LEFT JOIN sales s ON s.id = r.sale_id
 WHERE r.server_received_at IS NULL AND p.kind = 'wallet' AND COALESCE(r.customer_id, s.customer_id) IN (?, ?)
UNION ALL
SELECT 'debit', p.currency, p.amount_minor
  FROM sale_voids v JOIN sales s ON s.id = v.sale_id JOIN sale_change_parts p ON p.sale_id = s.id
 WHERE v.server_received_at IS NULL AND p.kind = 'wallet' AND s.customer_id IN (?, ?)
UNION ALL
SELECT 'credit', t.currency, t.amount_minor
  FROM sale_voids v JOIN sales s ON s.id = v.sale_id JOIN sale_tenders t ON t.sale_id = s.id
 WHERE v.server_received_at IS NULL AND t.kind = 'wallet' AND s.customer_id IN (?, ?)
`;

/** The ten parameters of WALLET_PENDING. */
export function walletPendingParams(
    customerId: string,
    survivorId: string,
): string[] {
    return Array.from({ length: 5 }, () => [customerId, survivorId]).flat();
}

function signed(row: WalletPendingRow): Money {
    const amount = money(row.currency, row.amount_minor);

    return row.sign === 'debit' ? money(row.currency, -amount.minor) : amount;
}

/**
 * Each currency the customer holds credit in, by code: the balance and
 * what may be spent. Currencies whose balance is zero are left out.
 */
export function tillWallet(
    synced: readonly WalletBalanceRow[],
    pending: readonly WalletPendingRow[],
): TillWalletBalance[] {
    const syncedMoney = synced.map((row) =>
        money(row.currency, row.balance_minor),
    );
    const pendingMoney = pending.map(signed);
    const balances = walletBalances([...syncedMoney, ...pendingMoney]);

    return balances
        .filter((balance) => balance.minor !== 0)
        .map((balance) => {
            const code = balance.currency;
            const base =
                walletBalances(
                    syncedMoney.filter((m) => m.currency === code),
                )[0] ?? zero(code);

            return {
                currency: code,
                balance,
                spendable: walletSpendable(
                    base,
                    pendingMoney.filter((m) => m.currency === code),
                ),
            };
        });
}

/** What may be spent in one currency; zero when the customer holds none. */
export function spendableIn(
    wallet: readonly TillWalletBalance[],
    currency: string,
): Money {
    return (
        wallet.find((w) => w.currency === currency)?.spendable ?? zero(currency)
    );
}

/**
 * WAL-04: the balances in a line for the customer sheet and the receipt,
 * by currency; null when the customer holds no store credit.
 */
export function walletText(
    wallet: readonly TillWalletBalance[],
): string | null {
    return wallet.length === 0
        ? null
        : wallet.map((w) => format(w.balance)).join(' · ');
}
