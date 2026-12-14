import type { CartTotals, Discount, Money } from '@pos/core';
import {
    createContext,
    useContext,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { totalQuantity } from '../quantity';
import { useTill } from '../till/TillProvider';
import {
    addLine,
    appendLine,
    changeQuantity,
    removeLine,
    reprice,
    updateLine,
    type CartLine,
} from './cart';
import { cartTotals, saleLinesOf } from './totals';
import type { TicketSnapshot } from '../tickets/tickets';

/**
 * The cart, shared by Sell and Pay (POS-04, POS-05, POS-12, ADR 0025): its
 * lines, the cart discount and the price level, each with the manager who
 * approved it when the cashier could not alone, and the open ticket it was
 * loaded from (ADR 0030). Totals come from @pos/core. Locking the till keeps
 * the cart.
 */
export type CartDiscount = { discount: Discount; approvedBy: string | null };

/**
 * ADR 0030: the open ticket the cart was loaded from, and the version it
 * was loaded at, so saving again adds the next version and paying closes it.
 */
export type CartTicket = {
    id: string;
    number: number;
    name: string | null;
    basedOn: string | null;
};

type CartValue = {
    lines: CartLine[];
    totals: CartTotals | null;
    count: string;
    cartDiscount: CartDiscount | null;
    /** The price level's key: retail, wholesale, or a custom level's id. */
    level: string;
    levelApprovedBy: string | null;
    ticket: CartTicket | null;
    /** The cart as an open ticket keeps it (TKT-01). */
    snapshot: () => TicketSnapshot;
    /** Replaces the cart with a ticket's saved cart (TKT-02). */
    load: (snapshot: TicketSnapshot, ticket: CartTicket) => void;
    add: (line: Omit<CartLine, 'quantity'> & { quantity?: string }) => void;
    append: (line: CartLine) => void;
    update: (index: number, line: CartLine) => void;
    change: (index: number, by: number) => void;
    remove: (index: number) => void;
    setCartDiscount: (discount: CartDiscount | null) => void;
    /** Switches the level and reprices the catalogue lines at it. */
    setLevel: (
        level: string,
        approvedBy: string | null,
        priceOf: (line: CartLine, level: string) => Money | null,
    ) => void;
    clear: () => void;
};

const CartContext = createContext<CartValue | null>(null);

export function CartProvider({ children }: { children: ReactNode }) {
    const { terms } = useTill();
    const [lines, setLines] = useState<CartLine[]>([]);
    const [cartDiscount, setCartDiscount] = useState<CartDiscount | null>(null);
    const [level, setLevelKey] = useState('retail');
    const [levelApprovedBy, setLevelApprovedBy] = useState<string | null>(null);
    const [ticket, setTicket] = useState<CartTicket | null>(null);

    const value = useMemo((): CartValue => {
        let totals: CartTotals | null = null;

        try {
            totals =
                lines.length === 0
                    ? null
                    : cartTotals(
                          saleLinesOf(lines),
                          terms,
                          cartDiscount?.discount,
                      );
        } catch {
            totals = null;
        }

        return {
            lines,
            totals,
            count: totalQuantity(lines.map((l) => l.quantity)),
            cartDiscount,
            level,
            levelApprovedBy,
            ticket,
            snapshot: () => ({
                lines,
                cartDiscount,
                level,
                levelApprovedBy,
            }),
            load: (saved, from) => {
                setLines(saved.lines);
                setCartDiscount(saved.cartDiscount);
                setLevelKey(saved.level);
                setLevelApprovedBy(saved.levelApprovedBy);
                setTicket(from);
            },
            add: (line) => setLines((current) => addLine(current, line)),
            append: (line) => setLines((current) => appendLine(current, line)),
            update: (index, line) =>
                setLines((current) => updateLine(current, index, line)),
            change: (index, by) =>
                setLines((current) => changeQuantity(current, index, by)),
            remove: (index) =>
                setLines((current) => removeLine(current, index)),
            setCartDiscount,
            setLevel: (next, approvedBy, priceOf) => {
                setLevelKey(next);
                setLevelApprovedBy(next === 'retail' ? null : approvedBy);
                setLines((current) =>
                    reprice(current, (line) => priceOf(line, next)),
                );
            },
            clear: () => {
                setLines([]);
                setCartDiscount(null);
                setLevelKey('retail');
                setLevelApprovedBy(null);
                setTicket(null);
            },
        };
    }, [lines, terms, cartDiscount, level, levelApprovedBy, ticket]);

    return (
        <CartContext.Provider value={value}>{children}</CartContext.Provider>
    );
}

export function useCart(): CartValue {
    const value = useContext(CartContext);

    if (value === null) {
        throw new Error('useCart needs a CartProvider.');
    }

    return value;
}
