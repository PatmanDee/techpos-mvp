import { Link, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { tintFor } from '@/lib/tint';

/** The server's pagination (App\Support\Http\Pagination::props). */
export type Pagination = {
    page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

/**
 * Sneat list tables. A table sits in a Card with `gap-0 py-0`: an optional
 * toolbar, then <DataTable>, then <TableFooter>.
 */
export function DataTable({ children }: { children: ReactNode }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-[0.9375rem]">{children}</table>
        </div>
    );
}

export function TableHead({ children }: { children: ReactNode }) {
    return (
        <thead className="border-y text-left">
            <tr>{children}</tr>
        </thead>
    );
}

export function TableBody({ children }: { children: ReactNode }) {
    return <tbody className="divide-y">{children}</tbody>;
}

/** A row that tints on hover, and when chosen. */
export function TableRow({
    chosen = false,
    className,
    children,
    ...props
}: React.ComponentProps<'tr'> & { chosen?: boolean }) {
    return (
        <tr
            className={cn(
                'transition-colors hover:bg-muted/40',
                chosen && 'bg-primary/5',
                className,
            )}
            {...props}
        >
            {children}
        </tr>
    );
}

/** Header cell. `first` and `last` line the edges up with the card padding. */
export function Th({
    first = false,
    last = false,
    className,
    children,
}: {
    first?: boolean;
    last?: boolean;
    className?: string;
    children?: ReactNode;
}) {
    return (
        <th
            className={cn(
                'px-4 py-4 font-medium whitespace-nowrap',
                first && 'pl-6',
                last && 'pr-6',
                className,
            )}
        >
            {children}
        </th>
    );
}

export function Td({
    first = false,
    last = false,
    className,
    children,
}: {
    first?: boolean;
    last?: boolean;
    className?: string;
    children?: ReactNode;
}) {
    return (
        <td
            className={cn(
                'px-4 py-3',
                first && 'pl-6',
                last && 'pr-6',
                className,
            )}
        >
            {children}
        </td>
    );
}

/** "Nothing here" spanning the whole table. */
export function EmptyRow({
    columns,
    children,
}: {
    columns: number;
    children: ReactNode;
}) {
    return (
        <tr>
            <td
                colSpan={columns}
                className="px-6 py-10 text-center text-muted-foreground"
            >
                {children}
            </td>
        </tr>
    );
}

/** A tinted square with two letters, for rows without a picture. */
export function InitialsTile({ id, name }: { id: string; name: string }) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex size-[2.375rem] shrink-0 items-center justify-center rounded-md text-sm font-semibold uppercase',
                tintFor(id),
            )}
        >
            {name.slice(0, 2)}
        </span>
    );
}

/** A tinted square with an icon, for rows of things. */
export function IconTile({
    icon: Icon,
    tone = 'bg-primary/16 text-primary',
}: {
    icon: React.ComponentType<{ className?: string }>;
    tone?: string;
}) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex size-[2.375rem] shrink-0 items-center justify-center rounded-md',
                tone,
            )}
        >
            <Icon className="size-5" />
        </span>
    );
}

/**
 * "Showing x to y of z" and the numbered pager. `href` builds the link for a
 * page, keeping the list's other query values.
 */
export function TableFooter({
    pagination,
    href,
}: {
    pagination: Pagination;
    href: (page: number) => string;
}) {
    const { t } = useTrans();

    if (pagination.total === 0) {
        return null;
    }

    return (
        <div
            className="flex flex-wrap items-center justify-between gap-3 border-t px-6 py-4"
            data-test="pager"
        >
            <span className="text-[0.9375rem] text-muted-foreground">
                {t('backoffice.table.showing', {
                    from: pagination.from ?? 0,
                    to: pagination.to ?? 0,
                    total: pagination.total,
                })}
            </span>
            {pagination.last_page > 1 && (
                <Pager
                    page={pagination.page}
                    last={pagination.last_page}
                    href={href}
                />
            )}
        </div>
    );
}

/**
 * Page numbers to show: the first, the last, and one either side of the
 * current page, with gaps (null) between runs.
 */
export function pageWindow(page: number, last: number): (number | null)[] {
    const pages: (number | null)[] = [];

    for (let p = 1; p <= last; p++) {
        if (p === 1 || p === last || Math.abs(p - page) <= 1) {
            pages.push(p);
        } else if (pages[pages.length - 1] !== null) {
            pages.push(null);
        }
    }

    return pages;
}

const SQUARE =
    'flex size-9 items-center justify-center rounded-md text-[0.9375rem] tabular-nums transition-colors';

/** Sneat pager: square page buttons, the current one in primary. */
function Pager({
    page,
    last,
    href,
}: {
    page: number;
    last: number;
    href: (page: number) => string;
}) {
    const { t } = useTrans();
    const idle = 'bg-secondary hover:bg-primary/16 hover:text-primary';
    const off = 'bg-secondary opacity-45';

    return (
        <nav
            className="flex items-center gap-1.5"
            aria-label={t('backoffice.table.pages')}
        >
            {page > 1 ? (
                <Link
                    href={href(page - 1)}
                    preserveScroll
                    className={cn(SQUARE, idle)}
                    aria-label={t('backoffice.table.previous')}
                >
                    <ChevronLeft className="size-4" />
                </Link>
            ) : (
                <span className={cn(SQUARE, off)} aria-hidden="true">
                    <ChevronLeft className="size-4" />
                </span>
            )}
            {pageWindow(page, last).map((p, i) =>
                p === null ? (
                    <span
                        key={`gap-${i}`}
                        className="px-1 text-muted-foreground"
                    >
                        …
                    </span>
                ) : p === page ? (
                    <span
                        key={p}
                        className={cn(
                            SQUARE,
                            'bg-primary text-primary-foreground shadow-[var(--primary-shadow)]',
                        )}
                        aria-current="page"
                    >
                        {p}
                    </span>
                ) : (
                    <Link
                        key={p}
                        href={href(p)}
                        preserveScroll
                        className={cn(SQUARE, idle)}
                        aria-label={t('backoffice.table.page', { page: p })}
                    >
                        {p}
                    </Link>
                ),
            )}
            {page < last ? (
                <Link
                    href={href(page + 1)}
                    preserveScroll
                    className={cn(SQUARE, idle)}
                    aria-label={t('backoffice.table.next')}
                >
                    <ChevronRight className="size-4" />
                </Link>
            ) : (
                <span className={cn(SQUARE, off)} aria-hidden="true">
                    <ChevronRight className="size-4" />
                </span>
            )}
        </nav>
    );
}

/**
 * Links to other pages of the current list: the current URL with `page`
 * set, keeping the filters (page 1 drops it).
 */
export function usePageHref(): (page: number) => string {
    const { url } = usePage();

    return (page: number): string => {
        const next = new URL(url, 'http://localhost');

        if (page > 1) {
            next.searchParams.set('page', String(page));
        } else {
            next.searchParams.delete('page');
        }

        return next.pathname + next.search;
    };
}
