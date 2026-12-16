import type { TaxCategory } from '@pos/core';
import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { useApp } from '../app-state';
import {
    taxCategory,
    type PriceRow,
    type TaxRateRow,
} from '../catalogue/prices';
import { useRows } from '../db/hooks';
import { dayKey } from '../when';
import {
    approvers,
    deviceManagers,
    rightsOf,
    type Approver,
    type Rights,
} from './rights';
import {
    tillFrom,
    type BusinessCurrencyRow,
    type BusinessRow,
    type ExchangeRateRow,
    type LevelRow,
    type Till,
} from './terms';

/**
 * The till's prices, rates and sale rules, worked out from the synced rows
 * and refreshed every minute so a scheduled rate starts on time offline
 * (ADR 0018, ADR 0025).
 */
export type TillLevel = { id: string; key: string; name: string };

type TillValue = Till & {
    businessName: string;
    shopName: string;
    taxFor: (category: string) => TaxCategory | null;
    /** VAT categories with a rate in force today, standard first (POS-06). */
    taxCategories: TaxCategory[];
    /** POS-12: Retail, Wholesale and the business's own, in its order. */
    levels: TillLevel[];
    /** What the cashier on the till may do alone (ADR 0025). */
    rights: Rights;
    /** Who can approve with their PIN, offline. */
    approvers: Approver[];
    /** DEV-02: who can sign this till out with their PIN. */
    deviceManagers: Approver[];
};

const TillContext = createContext<TillValue | null>(null);

export function TillProvider({ children }: { children: ReactNode }) {
    const { db, session, cashier } = useApp();
    const storeId = session?.device.store_id ?? '';
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 60_000);

        return () => clearInterval(timer);
    }, []);

    const [business] = useRows<BusinessRow & { vat_registered: number | null }>(
        db,
        'SELECT name, trading_name, base_currency, pricing_mode, prices_include_tax, change_rounding, vat_registered FROM businesses LIMIT 1',
    );
    const [store] = useRows<{ name: string }>(
        db,
        'SELECT name FROM stores WHERE id = ?',
        [storeId],
    );
    const currencies = useRows<BusinessCurrencyRow>(
        db,
        'SELECT currency, smallest_cash_minor, price_step_minor, price_rounding, archived_at, position FROM business_currencies',
    );
    const rates = useRows<ExchangeRateRow>(
        db,
        'SELECT store_id, currency, rate, effective_at, seq FROM exchange_rates',
    );
    const levels = useRows<LevelRow & { name: string | null }>(
        db,
        'SELECT id, key, name FROM price_levels ORDER BY position, name',
    );
    const roles = useRows<{
        id: string;
        permissions: string | null;
        limits: string | null;
    }>(
        db,
        'SELECT id, permissions, limits FROM roles WHERE archived_at IS NULL',
    );
    const members = useRows<{
        id: string;
        role_id: string | null;
        display_name: string | null;
        pin_hash: string | null;
    }>(
        db,
        'SELECT id, role_id, display_name, pin_hash FROM memberships WHERE deactivated_at IS NULL ORDER BY display_name COLLATE NOCASE',
    );
    const prices = useRows<PriceRow>(
        db,
        'SELECT variant_id, pack_id, price_level_id, store_id, currency, price_minor FROM variant_prices',
        [],
        500,
    );
    const taxRates = useRows<TaxRateRow>(
        db,
        'SELECT category, rate_percent, effective_from FROM tax_rates',
    );

    const till = useMemo(
        () =>
            tillFrom({
                business,
                currencies,
                rates,
                levels,
                prices,
                storeId,
                at: now,
            }),
        [business, currencies, rates, levels, prices, storeId, now],
    );
    const today = dayKey(now);
    const vatRegistered = business?.vat_registered !== 0;
    const taxFor = useCallback(
        (category: string) =>
            taxCategory(category, taxRates, today, vatRegistered),
        [taxRates, today, vatRegistered],
    );

    const taxCategories = useMemo(() => {
        const codes = [...new Set(taxRates.map((r) => r.category))].sort(
            (a, b) => Number(b === 'standard') - Number(a === 'standard'),
        );

        return codes.flatMap(
            (code) => taxCategory(code, taxRates, today, vatRegistered) ?? [],
        );
    }, [taxRates, today, vatRegistered]);
    const tillLevels = useMemo(
        () =>
            levels.map((level) => ({
                id: level.id,
                key: level.key ?? level.id,
                name: level.name ?? level.key ?? '',
            })),
        [levels],
    );
    const staff = useMemo(() => {
        const role = members.find(
            (m) => m.id === cashier?.membershipId,
        )?.role_id;

        return {
            rights: rightsOf(roles.find((r) => r.id === role)),
            approvers: approvers(members, roles),
            deviceManagers: deviceManagers(members, roles),
        };
    }, [members, roles, cashier]);

    const value = useMemo(
        () => ({
            ...till,
            ...staff,
            taxCategories,
            levels: tillLevels,
            businessName:
                business?.trading_name ??
                business?.name ??
                session?.device.business_name ??
                '',
            shopName: store?.name ?? '',
            taxFor,
        }),
        [
            till,
            staff,
            taxCategories,
            tillLevels,
            business,
            store,
            session,
            taxFor,
        ],
    );

    return (
        <TillContext.Provider value={value}>{children}</TillContext.Provider>
    );
}

export function useTill(): TillValue {
    const value = useContext(TillContext);

    if (value === null) {
        throw new Error('useTill needs a TillProvider.');
    }

    return value;
}
