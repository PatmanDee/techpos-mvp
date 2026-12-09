import {
    createContext,
    useContext,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { cartTotals } from '../sale';
import { useTill } from '../till/TillProvider';
import { totalQuantity } from '../quantity';
import { addLine, changeQuantity, removeLine, type CartLine } from './cart';

type CartValue = {
    lines: CartLine[];
    totals: ReturnType<typeof cartTotals> | null;
    count: string;
    add: (line: Omit<CartLine, 'quantity'> & { quantity?: string }) => void;
    change: (index: number, by: number) => void;
    remove: (index: number) => void;
    clear: () => void;
};

const CartContext = createContext<CartValue | null>(null);

export function CartProvider({ children }: { children: ReactNode }) {
    const { terms } = useTill();
    const [lines, setLines] = useState<CartLine[]>([]);

    const value = useMemo(() => {
        let totals: CartValue['totals'] = null;

        try {
            totals = lines.length === 0 ? null : cartTotals(lines, terms);
        } catch {
            totals = null;
        }

        return {
            lines,
            totals,
            count: totalQuantity(lines.map((l) => l.quantity)),
            add: (line: Omit<CartLine, 'quantity'> & { quantity?: string }) =>
                setLines((current) => addLine(current, line)),
            change: (index: number, by: number) =>
                setLines((current) => changeQuantity(current, index, by)),
            remove: (index: number) =>
                setLines((current) => removeLine(current, index)),
            clear: () => setLines([]),
        };
    }, [lines, terms]);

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
