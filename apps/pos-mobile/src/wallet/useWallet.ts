import { useMemo } from 'react';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { TILL_WALLET } from '../sync/connector';
import { useSync } from '../sync/SyncProvider';
import {
    tillWallet,
    WALLET_PENDING,
    walletPendingParams,
    type TillWalletBalance,
    type WalletBalanceRow,
    type WalletPendingRow,
} from './wallet';

export type TillWalletState = {
    /** The TillWallet flag (ADR 0032), from GET /api/v1/device. */
    on: boolean;
    balances: TillWalletBalance[];
    /** When the synced balance was last brought up to date; null before the first sync. */
    asOf: Date | null;
};

/**
 * WAL-01, ADR 0032: a customer's store credit as this till knows it, for
 * the customer sheet, the Pay screen and the receipt. Balances are kept by
 * the customer the server merged them into, if any.
 */
export function useWallet(
    customerId: string | null,
    survivorId: string | null = null,
): TillWalletState {
    const { db } = useApp();
    const { lastSyncedAt } = useSync();
    const flag = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [TILL_WALLET],
    );
    const owner = survivorId ?? customerId ?? '';
    const synced = useRows<WalletBalanceRow>(
        db,
        'SELECT currency, balance_minor FROM wallet_balances WHERE customer_id = ?',
        [owner],
    );
    const pending = useRows<WalletPendingRow>(
        db,
        WALLET_PENDING,
        walletPendingParams(customerId ?? '', owner),
    );

    return useMemo(
        () => ({
            on: flag[0]?.value === '1',
            balances: customerId === null ? [] : tillWallet(synced, pending),
            asOf: lastSyncedAt,
        }),
        [flag, customerId, synced, pending, lastSyncedAt],
    );
}

/** Only the TillWallet flag. */
export function useWalletOn(): boolean {
    const { db } = useApp();
    const flag = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [TILL_WALLET],
    );

    return flag[0]?.value === '1';
}
