import { useMemo } from 'react';
import { useCart } from '../cart/CartProvider';
import { shortages, type Shortage } from './shortages';
import { useStock } from './StockProvider';

/**
 * POS-09: the cart's items this till would take below zero. Empty until
 * the till has levels to go by (the Inventory module and a first sync).
 */
export function useShortages(): Shortage[] {
    const cart = useCart();
    const stock = useStock();

    return useMemo(
        () =>
            stock.ready
                ? shortages(
                      cart.lines.map((line) => ({
                          variantId:
                              line.kind === 'item' ? line.variantId : null,
                          packFactor:
                              line.packId === null
                                  ? null
                                  : (stock.packFactors.get(line.packId) ??
                                    null),
                          quantity: line.quantity,
                      })),
                      stock.items,
                      stock.levels,
                  )
                : [],
        [cart.lines, stock],
    );
}
