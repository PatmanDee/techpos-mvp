import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** Other pages that count as this item (e.g. every Settings tab). */
    matches?: NonNullable<InertiaLinkProps['href']>[];
    /** A count badge from real data (ADR 0024), with what it counts for screen readers. */
    badge?: NavBadge | null;
};

export type NavBadge = { count: number; label: string };
