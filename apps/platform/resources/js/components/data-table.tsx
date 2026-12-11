import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ChevronLeft,
    ChevronRight,
    ChevronsUpDown,
    EllipsisVertical,
} from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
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

/** The server's sort (App\Support\Http\Sorting::props). */
export type Sort = { key: string; direction: 'asc' | 'desc' };

/** The page sizes the server takes (App\Support\Http\Pagination::SIZES). */
export const PAGE_SIZES = [10, 25, 50, 100] as const;

/**
 * Sneat list tables. A table sits in a Card with `gap-0 py-0`: an optional
 * toolbar, then <DataTable>, then <TableFooter>.
 */
export function DataTable({ children }: { children: ReactNode }) {
    return (
        <div className="@container overflow-x-auto">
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

/**
 * A header cell that sorts the list on the server: a click sorts by the
 * column, a second click turns the order round. The current page goes back
 * to 1; the filters and page size stay.
 */
export function SortTh({
    column,
    sort,
    first = false,
    last = false,
    className,
    children,
}: {
    column: string;
    sort: Sort;
    first?: boolean;
    last?: boolean;
    className?: string;
    children: ReactNode;
}) {
    const { t } = useTrans();
    const href = useListHref();
    const active = sort.key === column;
    const ascending = sort.direction === 'asc';
    const Icon = active ? (ascending ? ArrowUp : ArrowDown) : ChevronsUpDown;

    return (
        <th
            aria-sort={
                active ? (ascending ? 'ascending' : 'descending') : undefined
            }
            className={cn(
                'px-4 py-4 font-medium whitespace-nowrap',
                first && 'pl-6',
                last && 'pr-6',
                className,
            )}
        >
            <Link
                href={href({
                    sort: column,
                    direction: active && ascending ? 'desc' : null,
                })}
                preserveScroll
                className="group inline-flex items-center gap-1 hover:text-primary"
                data-test={`sort-${column}`}
            >
                {children}
                <Icon
                    aria-hidden="true"
                    className={cn(
                        'size-3.5',
                        active
                            ? 'text-primary'
                            : 'text-muted-foreground/60 group-hover:text-primary',
                    )}
                />
                <span className="sr-only">{t('backoffice.table.sort')}</span>
            </Link>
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

/**
 * "Nothing here" spanning the whole table. The content is pinned to the
 * visible width of the scrolling wrapper (a CSS container), so on a phone
 * it is not centred across columns that are off screen. The wrapper must
 * have `@container` (DataTable's does).
 */
export function EmptyRow({
    columns,
    children,
}: {
    columns: number;
    children: ReactNode;
}) {
    return (
        <tr>
            <td colSpan={columns} className="p-0">
                <div className="sticky left-0 w-[100cqw] max-w-full px-6 py-10 text-center text-muted-foreground has-[[data-test]]:py-0">
                    {children}
                </div>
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

/** A product's photo thumbnail, or its initials when it has none. */
export function Thumb({
    src,
    id,
    name,
}: {
    src: string | null;
    id: string;
    name: string;
}) {
    if (src === null) {
        return <InitialsTile id={id} name={name} />;
    }

    return (
        <img
            src={src}
            alt=""
            loading="lazy"
            className="size-[2.375rem] shrink-0 rounded-md bg-muted object-cover"
        />
    );
}

/**
 * The "⋮" button at the end of a row, for the less common actions
 * (archive, restore, deactivate). Children are DropdownMenuItems.
 */
export function RowMenu({
    label,
    children,
    test,
}: {
    label: string;
    children: ReactNode;
    test?: string;
}) {
    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    className="size-9"
                    aria-label={label}
                    data-test={test}
                >
                    <EllipsisVertical className="size-[1.125rem]" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-40">
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** One figure in a list's summary: null while it is still loading. */
export type Figure = {
    key: string;
    label: string;
    /** A count, or an amount already formatted as text. */
    value: number | string | null;
    icon: ComponentType<{ className?: string }>;
    tone: string;
    hint?: string;
};

/**
 * Sneat's figures above a list: one card, a column per figure with its
 * label, number and a tinted icon, divided by lines.
 */
export function SummaryFigures({ figures }: { figures: Figure[] }) {
    return (
        <Card className="gap-0 py-0" data-test="summary">
            <dl
                className={cn(
                    'grid divide-y sm:grid-cols-2 sm:divide-y-0',
                    figures.length > 3 ? 'lg:grid-cols-4' : 'lg:grid-cols-3',
                    'lg:divide-x',
                )}
            >
                {figures.map((figure) => (
                    <div
                        key={figure.key}
                        className="flex items-start justify-between gap-4 px-6 py-5"
                        data-test={`figure-${figure.key}`}
                    >
                        <div className="min-w-0 space-y-1">
                            <dt className="text-[0.9375rem] text-muted-foreground">
                                {figure.label}
                            </dt>
                            <dd className="text-2xl font-medium tabular-nums">
                                {figure.value === null ? (
                                    <Skeleton className="h-8 w-12" />
                                ) : (
                                    figure.value
                                )}
                            </dd>
                            {figure.hint && (
                                <dd className="text-[0.8125rem] text-muted-foreground">
                                    {figure.hint}
                                </dd>
                            )}
                        </div>
                        <span
                            aria-hidden="true"
                            className={cn(
                                'flex size-[2.625rem] shrink-0 items-center justify-center rounded-md',
                                figure.tone,
                            )}
                        >
                            <figure.icon className="size-6" />
                        </span>
                    </div>
                ))}
            </dl>
        </Card>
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
 * page, keeping the list's other query values. With `sizes`, a rows-per-page
 * menu too (only lists whose server reads `per_page`).
 */
export function TableFooter({
    pagination,
    href,
    sizes = false,
}: {
    pagination: Pagination;
    href: (page: number) => string;
    sizes?: boolean;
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
            <div className="flex flex-wrap items-center gap-4">
                {sizes && pagination.total > PAGE_SIZES[0] && (
                    <RowsPerPage perPage={pagination.per_page} />
                )}
                <span className="text-[0.9375rem] text-muted-foreground">
                    {t('backoffice.table.showing', {
                        from: pagination.from ?? 0,
                        to: pagination.to ?? 0,
                        total: pagination.total,
                    })}
                </span>
            </div>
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

/** The rows-per-page menu; a new size starts again from page 1. */
function RowsPerPage({ perPage }: { perPage: number }) {
    const { t } = useTrans();
    const href = useListHref();

    return (
        <label className="flex items-center gap-2 text-[0.9375rem] text-muted-foreground">
            {t('backoffice.table.rows_per_page')}
            <Select
                value={String(perPage)}
                onValueChange={(value) =>
                    router.visit(href({ per_page: value }), {
                        preserveScroll: true,
                    })
                }
            >
                <SelectTrigger
                    className="h-9 w-20"
                    aria-label={t('backoffice.table.rows_per_page')}
                    data-test="rows-per-page"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {PAGE_SIZES.map((size) => (
                        <SelectItem key={size} value={String(size)}>
                            {size}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </label>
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
 * Links to the current list with some query values changed (null or ''
 * drops one). Changing anything but the page starts again from page 1.
 */
export function useListHref(): (
    changes: Record<string, string | number | null>,
) => string {
    const { url } = usePage();

    return (changes) => {
        const next = new URL(url, 'http://localhost');

        for (const [key, value] of Object.entries(changes)) {
            if (value === null || value === '') {
                next.searchParams.delete(key);
            } else {
                next.searchParams.set(key, String(value));
            }
        }

        if (!('page' in changes)) {
            next.searchParams.delete('page');
        }

        return next.pathname + next.search;
    };
}

/**
 * Links to other pages of the current list: the current URL with `page`
 * set, keeping the filters, sort and size (page 1 drops it).
 */
export function usePageHref(): (page: number) => string {
    const href = useListHref();

    return (page: number): string => href({ page: page > 1 ? page : null });
}
