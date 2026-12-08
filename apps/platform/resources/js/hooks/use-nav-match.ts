import { useCurrentUrl } from '@/hooks/use-current-url';
import { toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

/**
 * Which navigation items match the current page. A link matches its own
 * page, the pages below it and its `matches`; among several matching links
 * only the longest one counts, so "Add product" (/business/products/create)
 * wins over "All products" (/business/products).
 */
export function useNavMatch(): {
    matches: (item: NavItem) => boolean;
    current: (items: NavItem[]) => NavItem | null;
} {
    const { isCurrentOrParentUrl } = useCurrentUrl();

    const length = (item: NavItem): number =>
        Math.max(
            ...[item.href, ...(item.matches ?? [])]
                .filter((href) => isCurrentOrParentUrl(href))
                .map((href) => toUrl(href).length),
            -1,
        );

    const matches = (item: NavItem): boolean => length(item) >= 0;

    const current = (items: NavItem[]): NavItem | null =>
        items.reduce<NavItem | null>(
            (best, item) =>
                length(item) > (best === null ? -1 : length(best))
                    ? item
                    : best,
            null,
        );

    return { matches, current };
}
