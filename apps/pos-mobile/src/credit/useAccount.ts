import { useMemo } from 'react';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { TILL_CREDIT } from '../sync/connector';
import { useSync } from '../sync/SyncProvider';
import {
    ACCOUNT_PENDING,
    accountPendingParams,
    tillAccount,
    type AccountBalanceRow,
    type AccountPendingRow,
    type AccountTermsRow,
    type TillAccount,
} from './credit';

export type TillAccountState = {
    /** The TillCredit flag (ADR 0033), from GET /api/v1/device. */
    on: boolean;
    /** The customer's account; null when credit was never set up for them. */
    account: TillAccount | null;
    /** When the synced balance was last brought up to date; null before the first sync. */
    asOf: Date | null;
};

/**
 * CRD-01, CRD-02, ADR 0033: a customer's account as this till knows it,
 * for the customer sheet, the Pay screen and the receipt. Terms and
 * balances are kept by the customer the server merged them into, if any.
 */
export function useAccount(
    customerId: string | null,
    survivorId: string | null = null,
): TillAccountState {
    const { db } = useApp();
    const { lastSyncedAt } = useSync();
    const flag = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [TILL_CREDIT],
    );
    const owner = survivorId ?? customerId ?? '';
    const terms = useRows<AccountTermsRow>(
        db,
        'SELECT credit_enabled, credit_currency, credit_limit_minor, credit_terms_days FROM customers WHERE id = ?',
        [owner],
    );
    const synced = useRows<AccountBalanceRow>(
        db,
        'SELECT currency, balance_minor FROM account_balances WHERE customer_id = ?',
        [owner],
    );
    const pending = useRows<AccountPendingRow>(
        db,
        ACCOUNT_PENDING,
        accountPendingParams(customerId ?? '', owner),
    );

    return useMemo(
        () => ({
            on: flag[0]?.value === '1',
            account:
                customerId === null
                    ? null
                    : tillAccount(terms[0] ?? null, synced, pending),
            asOf: lastSyncedAt,
        }),
        [flag, customerId, terms, synced, pending, lastSyncedAt],
    );
}
