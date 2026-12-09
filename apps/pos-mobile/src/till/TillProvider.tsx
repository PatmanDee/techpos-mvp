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
type TillValue = Till & {
    businessName: string;
    shopName: string;
    taxFor: (category: string) => TaxCategory | null;
};

const TillContext = createContext<TillValue | null>(null);

export function TillProvider({ children }: { children: ReactNode }) {
    const { db, session } = useApp();
    const storeId = session?.device.store_id ?? '';
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 60_000);

        return () => clearInterval(timer);
    }, []);

    const [business] = useRows<BusinessRow>(
        db,
        'SELECT name, trading_name, base_currency, pricing_mode, prices_include_tax, change_rounding FROM businesses LIMIT 1',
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
    const levels = useRows<LevelRow>(db, 'SELECT id, key FROM price_levels');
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
    const taxFor = useCallback(
        (category: string) => taxCategory(category, taxRates, today),
        [taxRates, today],
    );

    const value = useMemo(
        () => ({
            ...till,
            businessName:
                business?.trading_name ??
                business?.name ??
                session?.device.business_name ??
                '',
            shopName: store?.name ?? '',
            taxFor,
        }),
        [till, business, store, session, taxFor],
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
