import { Info } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * ADR 0024: a one-line explanation of a word people may not know (SKU, VAT
 * category, price level, counter, sync), shown where the word first appears
 * on a page or in a dialog. Always visible, because a hover tooltip cannot
 * be read on a phone.
 */
export function Hint({
    children,
    className,
    id,
}: {
    children: ReactNode;
    className?: string;
    id?: string;
}) {
    return (
        <p
            id={id}
            className={cn(
                'flex items-start gap-1.5 text-[0.8125rem] text-muted-foreground',
                className,
            )}
        >
            <Info
                aria-hidden="true"
                className="mt-[0.1875rem] size-3.5 shrink-0"
            />
            <span>{children}</span>
        </p>
    );
}
