import { useState } from 'react';

/**
 * A dialog's open state that its own button can drive, or the caller can,
 * through `open` and `onOpenChange` (for example from an item in a row's
 * "⋮" menu, ADR 0024).
 */
export function useDialogState(
    open?: boolean,
    onOpenChange?: (open: boolean) => void,
): [boolean, (open: boolean) => void] {
    const [own, setOwn] = useState(false);

    return [
        open ?? own,
        (next) => {
            setOwn(next);
            onOpenChange?.(next);
        },
    ];
}
