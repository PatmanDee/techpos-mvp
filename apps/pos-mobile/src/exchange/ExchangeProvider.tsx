import type { RefundTotals } from '@pos/core';
import {
    createContext,
    useContext,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import type { RefundSale, RefundSourceLine } from '../refund/save';

/**
 * RET-04 (ADR 0026 part 9, ADR 0025 slice 11): an exchange in progress,
 * from the moment the returned goods are picked on the refund screen until
 * the new sale is completed on Pay or the cashier cancels it on Sell.
 * Nothing is written until then. Locking the till keeps it, like the cart.
 */
export type ExchangeStart = {
    sale: RefundSale & { receipt_number: string };
    lines: RefundSourceLine[];
    /** What the returned goods give back, from planRefund. */
    plan: RefundTotals;
    /** Sale line ids marked damaged: they do not go back to stock. */
    damaged: string[];
    approvedBy: string | null;
    reason: string | null;
    /** The rates stored on the sale's tenders and change, for paying the rest back. */
    parts: { currency: string; rate: string }[];
};

type ExchangeValue = {
    exchange: ExchangeStart | null;
    start: (exchange: ExchangeStart) => void;
    clear: () => void;
};

const ExchangeContext = createContext<ExchangeValue | null>(null);

export function ExchangeProvider({ children }: { children: ReactNode }) {
    const [exchange, setExchange] = useState<ExchangeStart | null>(null);

    const value = useMemo(
        (): ExchangeValue => ({
            exchange,
            start: setExchange,
            clear: () => setExchange(null),
        }),
        [exchange],
    );

    return (
        <ExchangeContext.Provider value={value}>
            {children}
        </ExchangeContext.Provider>
    );
}

export function useExchange(): ExchangeValue {
    const value = useContext(ExchangeContext);

    if (value === null) {
        throw new Error('useExchange needs an ExchangeProvider.');
    }

    return value;
}
