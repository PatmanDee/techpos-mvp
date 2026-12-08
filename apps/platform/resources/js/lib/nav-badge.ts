import type { NavBadge } from '@/types';

/** A badge for a count, or none for zero or a count the person may not see. */
export function navBadge(
    count: number | null | undefined,
    label: (count: number) => string,
): NavBadge | null {
    return count ? { count, label: label(count) } : null;
}
