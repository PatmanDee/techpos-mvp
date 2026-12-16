import * as SecureStore from 'expo-secure-store';
import { randomHex } from './ids';
import type { Mark } from './leave/leave';

/**
 * What a registered phone keeps, in the Android Keystore-backed secure
 * store (ADR 0005): the server address, the device token and the key of
 * the encrypted local database. Lost on uninstall, which is the intent.
 */
export type Device = {
    id: string;
    code: string;
    name: string;
    receipt_prefix: string;
    store_id: string;
    business_id: string;
    business_name: string;
};

export type Session = {
    apiUrl: string;
    token: string;
    device: Device;
};

const KEYS = {
    apiUrl: 'zimorbit.api_url',
    token: 'zimorbit.device_token',
    device: 'zimorbit.device',
    dbKey: 'zimorbit.db_key',
    mark: 'zimorbit.leaving',
} as const;

export async function loadSession(): Promise<Session | null> {
    const [apiUrl, token, device] = await Promise.all([
        SecureStore.getItemAsync(KEYS.apiUrl),
        SecureStore.getItemAsync(KEYS.token),
        SecureStore.getItemAsync(KEYS.device),
    ]);

    if (apiUrl === null || token === null || device === null) {
        return null;
    }

    return { apiUrl, token, device: JSON.parse(device) as Device };
}

export async function saveSession(session: Session): Promise<void> {
    await SecureStore.setItemAsync(KEYS.apiUrl, session.apiUrl);
    await SecureStore.setItemAsync(KEYS.token, session.token);
    await SecureStore.setItemAsync(KEYS.device, JSON.stringify(session.device));
    await saveMark(null);
}

export async function forgetSession(): Promise<void> {
    await Promise.all([
        SecureStore.deleteItemAsync(KEYS.token),
        SecureStore.deleteItemAsync(KEYS.device),
    ]);
}

/** DEV-02, ADR 0025 slice 19: a sign-out or retirement not finished yet. */
export async function loadMark(): Promise<Mark | null> {
    const mark = await SecureStore.getItemAsync(KEYS.mark);

    return mark === 'leaving' || mark === 'retired' || mark === 'clearing'
        ? mark
        : null;
}

export async function saveMark(mark: Mark | null): Promise<void> {
    if (mark === null) {
        await SecureStore.deleteItemAsync(KEYS.mark);
    } else {
        await SecureStore.setItemAsync(KEYS.mark, mark);
    }
}

export async function lastApiUrl(): Promise<string | null> {
    return SecureStore.getItemAsync(KEYS.apiUrl);
}

/** The SQLCipher key for the local database, made once per install. */
export async function databaseKey(): Promise<string> {
    const existing = await SecureStore.getItemAsync(KEYS.dbKey);

    if (existing !== null) {
        return existing;
    }

    const key = randomHex(32);
    await SecureStore.setItemAsync(KEYS.dbKey, key);

    return key;
}
