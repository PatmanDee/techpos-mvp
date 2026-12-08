import { cn } from '@/lib/utils';
import type { NavBadge as Badge } from '@/types';

/**
 * A sidebar count (ADR 0024): a small warning pill on the right of a link.
 * Screen readers hear what it counts. On the icon rail it shrinks to a dot
 * on the icon's corner.
 */
export function NavBadge({
    badge,
    className,
}: {
    badge: Badge | null | undefined;
    className?: string;
}) {
    if (!badge) {
        return null;
    }

    return (
        <>
            <span
                aria-hidden="true"
                className={cn(
                    'ml-auto flex h-5 min-w-5 items-center justify-center rounded-full bg-warning/16 px-1.5 text-[0.75rem] font-semibold text-warning tabular-nums group-data-[collapsible=icon]:hidden',
                    className,
                )}
                title={badge.label}
                data-test="nav-badge"
            >
                {badge.count > 99 ? '99+' : badge.count}
            </span>
            <span
                aria-hidden="true"
                className="absolute top-1.5 left-6 hidden size-2 rounded-full bg-warning ring-2 ring-sidebar group-data-[collapsible=icon]:block"
            />
            <span className="sr-only">{badge.label}</span>
        </>
    );
}
