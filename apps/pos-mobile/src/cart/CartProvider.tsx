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
    /** POS-07, ADR 0031: the customer attached to the sale, by id only. */
    customerId: string | null;
    ticket: CartTicket | null;
    /**
     * TKT-02, ADR 0030 part 6b: other tickets added to the cart's ticket;
     * saving or paying it closes them as merged into it.
     */
    merged: CartTicket[];
    /** The cart as an open ticket keeps it (TKT-01). */
    snapshot: () => TicketSnapshot;
    /** Replaces the cart with a ticket's saved cart (TKT-02). */
    load: (snapshot: TicketSnapshot, ticket: CartTicket) => void;
    /**
     * TKT-02: the cart with another ticket's lines merged in (mergeTickets).
     * A cart with no ticket becomes that ticket; otherwise it is merged into
     * the cart's ticket when the cart is saved or paid.
     */
    addTicket: (merged: TicketSnapshot, ticket: CartTicket) => void;
    /**
     * TKT-02: what is left after a split. The cart's ticket, if it has one,
     * is now at `basedOn`, the save of what is left, and any tickets added
     * to it were merged by that save.
     */
    afterSplit: (keep: TicketSnapshot, basedOn: string | null) => void;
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
    /**
     * CUS-04: attaches a customer and switches to the level they buy at,
     * with no approval: the server accepts the customer's own level.
     */
    setCustomer: (
        customerId: string,
        level: string,
        priceOf: (line: CartLine, level: string) => Money | null,
    ) => void;
    /**
     * Takes the customer off. The cart goes back to Retail unless the
     * cashier may choose a level (keepLevel), as the level was theirs.
     */
    removeCustomer: (
        keepLevel: boolean,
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
    const [customerId, setCustomerId] = useState<string | null>(null);
    const [ticket, setTicket] = useState<CartTicket | null>(null);
    const [merged, setMerged] = useState<CartTicket[]>([]);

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
            customerId,
            ticket,
            merged,
            snapshot: () => ({
                lines,
                cartDiscount,
                level,
                levelApprovedBy,
                ...(customerId === null ? {} : { customerId }),
            }),
            load: (saved, from) => {
                setLines(saved.lines);
                setCartDiscount(saved.cartDiscount);
                setLevelKey(saved.level);
                setLevelApprovedBy(saved.levelApprovedBy);
                setCustomerId(saved.customerId ?? null);
                setTicket(from);
                setMerged([]);
            },
            addTicket: (saved, from) => {
                setLines(saved.lines);
                setCartDiscount(saved.cartDiscount);
                // mergeTickets keeps the one customer either ticket names.
                setCustomerId(saved.customerId ?? null);

                if (ticket === null) {
                    setLevelKey(saved.level);
                    setLevelApprovedBy(saved.levelApprovedBy);
                    setTicket(from);
                } else {
                    setMerged((current) => [...current, from]);
                }
            },
            afterSplit: (keep, basedOn) => {
                setLines(keep.lines);
                setCartDiscount(keep.cartDiscount);
                setTicket((current) =>
                    current === null ? null : { ...current, basedOn },
                );
                setMerged([]);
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
            setCustomer: (id, next, priceOf) => {
                setCustomerId(id);
                setLevelKey(next);
                setLevelApprovedBy(null);
                setLines((current) =>
                    reprice(current, (line) => priceOf(line, next)),
                );
            },
            removeCustomer: (keepLevel, priceOf) => {
                setCustomerId(null);

                if (!keepLevel) {
                    setLevelKey('retail');
                    setLevelApprovedBy(null);
                    setLines((current) =>
                        reprice(current, (line) => priceOf(line, 'retail')),
                    );
                }
            },
            clear: () => {
                setLines([]);
                setCartDiscount(null);
                setLevelKey('retail');
                setLevelApprovedBy(null);
                setCustomerId(null);
                setTicket(null);
                setMerged([]);
            },
        };
    }, [
        lines,
        terms,
        cartDiscount,
        level,
        levelApprovedBy,
        customerId,
        ticket,
        merged,
    ]);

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
