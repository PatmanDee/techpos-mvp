import { createContext, useContext } from 'react';
import type { BreadcrumbItem } from '@/types';

/**
 * The current page's breadcrumbs, from its layout props. Page titles show
 * the ones that lead elsewhere in front of the title (ADR 0024).
 */
export const BreadcrumbsContext = createContext<BreadcrumbItem[]>([]);

export function useBreadcrumbs(): BreadcrumbItem[] {
    return useContext(BreadcrumbsContext);
}
