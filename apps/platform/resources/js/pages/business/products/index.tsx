import { Head, Link, router } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    Pencil,
    Plus,
    Search,
    Upload,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import productRoutes, { bulk, index } from '@/routes/business/products';
import importRoutes from '@/routes/business/products/import';

type Row = {
    id: string;
    name: string;
    category: string | null;
    variants: number;
    packs: number;
    /** The first variant's unit (ADR 0020): its price is per this unit. */
    unit: string | null;
    sku: string | null;
    barcode: string | null;
    price: string | null;
    cost: string | null;
    margin: string | null;
    below_cost: boolean;
    available_for_sale: boolean;
    archived: boolean;
};

type Pagination = {
    page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

type Props = {
    products: Row[];
    pagination: Pagination;
    categories: { id: string; name: string; archived: boolean }[];
    filters: { q: string; category_id: string | null; archived: boolean };
    canSeeCosts: boolean;
    baseCurrency: string;
};

const ALL = 'all';
const ACTIVE = 'active';
const ARCHIVED = 'archived';

/** Sneat tints for the product tiles; a product keeps its colour. */
const TINTS = [
    'bg-primary/16 text-primary',
    'bg-success/16 text-success',
    'bg-info/16 text-info',
    'bg-warning/16 text-warning',
    'bg-destructive/16 text-destructive-foreground',
];

function tintFor(id: string): string {
    let hash = 0;

    for (const char of id) {
        hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
    }

    return TINTS[hash % TINTS.length];
}

/**
 * Page numbers to show: the first, the last, and two either side of the
 * current page, with gaps (null) between runs.
 */
function pageWindow(page: number, last: number): (number | null)[] {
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

/**
 * PRD-01, ADR 0017: the products, with the Retail price, and for people who
 * may see costs the cost, the margin and a below-cost warning. Pages of 50;
 * products ticked on a page, or every product matching the filters, can be
 * bulk edited (PRD-14, ADR 0021). Laid out like Sneat's list tables: one card
 * with filters, a toolbar, the table and a numbered pager.
 */
export default function Products({
    products,
    pagination,
    categories,
    filters,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const [q, setQ] = useState(filters.q);
    const [chosen, setChosen] = useState<string[]>([]);

    const query = (
        merged: Props['filters'],
    ): Record<string, string | number> => ({
        ...(merged.q ? { q: merged.q } : {}),
        ...(merged.category_id ? { category_id: merged.category_id } : {}),
        ...(merged.archived ? { archived: 1 } : {}),
    });

    const go = (next: Partial<Props['filters']>, page = 1): void => {
        const merged = { ...filters, q, ...next };
        setChosen([]);
        router.get(
            index.url({
                query: { ...query(merged), ...(page > 1 ? { page } : {}) },
            }),
            {},
            { preserveState: true, replace: true },
        );
    };

    const selectable = !filters.archived;
    const pageIds = products.map((product) => product.id);
    const allOnPage =
        pageIds.length > 0 && pageIds.every((id) => chosen.includes(id));
    const toggle = (id: string, on: boolean): void =>
        setChosen(on ? [...chosen, id] : chosen.filter((c) => c !== id));

    const search = (event: FormEvent): void => {
        event.preventDefault();
        go({ q });
    };

    const filtered =
        filters.q !== '' || filters.category_id !== null || filters.archived;
    // Product, SKU, price, status and actions, plus the optional columns.
    const columns = 5 + (selectable ? 1 : 0) + (canSeeCosts ? 2 : 0);

    return (
        <>
            <Head title={t('backoffice.products.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.products.title')}
                    description={t('backoffice.products.description')}
                />

                <Card className="gap-0 py-0">
                    {/* Filters */}
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.products.filters')}
                        </h2>
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <Select
                                value={filters.category_id ?? ALL}
                                onValueChange={(value) =>
                                    go({
                                        category_id:
                                            value === ALL ? null : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-full"
                                    aria-label={t(
                                        'backoffice.products.category',
                                    )}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t(
                                            'backoffice.products.all_categories',
                                        )}
                                    </SelectItem>
                                    {categories.map((category) => (
                                        <SelectItem
                                            key={category.id}
                                            value={category.id}
                                        >
                                            {category.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select
                                value={filters.archived ? ARCHIVED : ACTIVE}
                                onValueChange={(value) =>
                                    go({ archived: value === ARCHIVED })
                                }
                            >
                                <SelectTrigger
                                    className="w-full"
                                    aria-label={t('backoffice.products.status')}
                                    data-test="status-filter"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ACTIVE}>
                                        {t('backoffice.products.status_active')}
                                    </SelectItem>
                                    <SelectItem value={ARCHIVED}>
                                        {t(
                                            'backoffice.products.status_archived',
                                        )}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    {/* Toolbar */}
                    <div className="flex flex-wrap items-center gap-3 border-t px-6 py-4">
                        <form onSubmit={search} className="w-full sm:w-72">
                            <Input
                                icon={Search}
                                type="search"
                                placeholder={t('backoffice.products.search')}
                                aria-label={t('backoffice.products.search')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </form>
                        <div className="flex flex-wrap gap-3 sm:ml-auto">
                            <Button
                                variant="secondary"
                                asChild
                                data-test="import-products"
                            >
                                <Link href={importRoutes.index()}>
                                    <Upload />
                                    {t('backoffice.products.import.title')}
                                </Link>
                            </Button>
                            <Button asChild data-test="add-product">
                                <Link href={productRoutes.create()}>
                                    <Plus />
                                    {t('backoffice.products.add')}
                                </Link>
                            </Button>
                        </div>
                    </div>

                    {/* Bulk editing */}
                    {selectable && pagination.total > 0 && (
                        <div
                            className="flex flex-wrap items-center gap-3 border-t bg-primary/5 px-6 py-3 text-[0.9375rem]"
                            data-test="bulk-bar"
                        >
                            {chosen.length > 0 ? (
                                <>
                                    <span className="font-medium text-primary">
                                        {t('backoffice.products.chosen', {
                                            count: chosen.length,
                                        })}
                                    </span>
                                    <Button size="sm" asChild>
                                        <Link
                                            href={bulk.url({
                                                query: { ids: chosen },
                                            })}
                                            data-test="bulk-chosen"
                                        >
                                            <Pencil />
                                            {t('backoffice.products.bulk_edit')}
                                        </Link>
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => setChosen([])}
                                    >
                                        {t('backoffice.products.clear_choice')}
                                    </Button>
                                </>
                            ) : (
                                <span className="text-muted-foreground">
                                    {t('backoffice.products.choose_hint')}
                                </span>
                            )}
                            <Button
                                size="sm"
                                variant="outline"
                                className="ml-auto"
                                asChild
                            >
                                <Link
                                    href={bulk.url({
                                        query: {
                                            all: 1,
                                            ...(filters.q
                                                ? { q: filters.q }
                                                : {}),
                                            ...(filters.category_id
                                                ? {
                                                      category_id:
                                                          filters.category_id,
                                                  }
                                                : {}),
                                        },
                                    })}
                                    data-test="bulk-all"
                                >
                                    {t('backoffice.products.bulk_edit_all', {
                                        count: pagination.total,
                                    })}
                                </Link>
                            </Button>
                        </div>
                    )}

                    {/* Table */}
                    <div className="overflow-x-auto">
                        <table className="w-full text-[0.9375rem]">
                            <thead className="border-y text-left">
                                <tr>
                                    {selectable && (
                                        <th className="w-12 py-4 pr-2 pl-6">
                                            <Checkbox
                                                aria-label={t(
                                                    'backoffice.products.choose_page',
                                                )}
                                                checked={allOnPage}
                                                disabled={products.length === 0}
                                                onCheckedChange={(checked) =>
                                                    setChosen(
                                                        checked === true
                                                            ? [
                                                                  ...new Set([
                                                                      ...chosen,
                                                                      ...pageIds,
                                                                  ]),
                                                              ]
                                                            : chosen.filter(
                                                                  (id) =>
                                                                      !pageIds.includes(
                                                                          id,
                                                                      ),
                                                              ),
                                                    )
                                                }
                                            />
                                        </th>
                                    )}
                                    <Th first={!selectable}>
                                        {t('backoffice.products.details')}
                                    </Th>
                                    <Th>{t('backoffice.products.sku')}</Th>
                                    <Th className="text-right">
                                        {t('backoffice.products.price')} (
                                        {baseCurrency})
                                    </Th>
                                    {canSeeCosts && (
                                        <>
                                            <Th className="text-right">
                                                {t('backoffice.products.cost')}
                                            </Th>
                                            <Th className="text-right">
                                                {t(
                                                    'backoffice.products.margin',
                                                )}
                                            </Th>
                                        </>
                                    )}
                                    <Th>{t('backoffice.products.status')}</Th>
                                    <Th className="pr-6 text-right">
                                        <span className="sr-only">
                                            {t('backoffice.products.actions')}
                                        </span>
                                    </Th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {products.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={columns}
                                            className="px-6 py-10 text-center text-muted-foreground"
                                        >
                                            {filtered
                                                ? t(
                                                      'backoffice.products.none_found',
                                                  )
                                                : t('backoffice.products.none')}
                                        </td>
                                    </tr>
                                )}
                                {products.map((product) => (
                                    <tr
                                        key={product.id}
                                        className={cn(
                                            'transition-colors hover:bg-muted/40',
                                            chosen.includes(product.id) &&
                                                'bg-primary/5',
                                        )}
                                        data-test="product-row"
                                    >
                                        {selectable && (
                                            <td className="py-3 pr-2 pl-6">
                                                <Checkbox
                                                    aria-label={t(
                                                        'backoffice.products.choose',
                                                        { name: product.name },
                                                    )}
                                                    checked={chosen.includes(
                                                        product.id,
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        toggle(
                                                            product.id,
                                                            checked === true,
                                                        )
                                                    }
                                                />
                                            </td>
                                        )}
                                        <Td first={!selectable}>
                                            <div className="flex items-center gap-3">
                                                <span
                                                    aria-hidden="true"
                                                    className={cn(
                                                        'flex size-[2.375rem] shrink-0 items-center justify-center rounded-md text-sm font-semibold uppercase',
                                                        tintFor(product.id),
                                                    )}
                                                >
                                                    {product.name.slice(0, 2)}
                                                </span>
                                                <div className="min-w-0">
                                                    <Link
                                                        href={productRoutes.edit(
                                                            product.id,
                                                        )}
                                                        className="font-medium text-foreground hover:text-primary"
                                                    >
                                                        {product.name}
                                                    </Link>
                                                    <div className="text-[0.8125rem] text-muted-foreground">
                                                        {[
                                                            product.category,
                                                            product.variants > 1
                                                                ? t(
                                                                      'backoffice.products.variants',
                                                                      {
                                                                          count: product.variants,
                                                                      },
                                                                  )
                                                                : null,
                                                            product.packs > 0
                                                                ? t(
                                                                      'backoffice.products.packs_count',
                                                                      {
                                                                          count: product.packs,
                                                                      },
                                                                  )
                                                                : null,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </div>
                                                </div>
                                            </div>
                                        </Td>
                                        <Td>
                                            <span className="font-mono text-[0.8125rem]">
                                                {product.sku}
                                            </span>
                                            {product.barcode && (
                                                <div className="font-mono text-[0.8125rem] text-muted-foreground">
                                                    {product.barcode}
                                                </div>
                                            )}
                                        </Td>
                                        <Td className="text-right tabular-nums">
                                            {product.price}
                                            {product.price !== null &&
                                                product.unit !== null &&
                                                product.unit !== 'each' && (
                                                    <div className="text-[0.8125rem] text-muted-foreground">
                                                        {t(
                                                            'backoffice.products.per_unit',
                                                            {
                                                                unit: product.unit,
                                                            },
                                                        )}
                                                    </div>
                                                )}
                                        </Td>
                                        {canSeeCosts && (
                                            <>
                                                <Td className="text-right tabular-nums">
                                                    {product.cost ?? (
                                                        <span className="text-[0.8125rem] text-muted-foreground">
                                                            {t(
                                                                'backoffice.products.no_cost',
                                                            )}
                                                        </span>
                                                    )}
                                                </Td>
                                                <Td className="text-right tabular-nums">
                                                    {product.margin !== null &&
                                                        t(
                                                            'backoffice.products.margin_value',
                                                            {
                                                                percent:
                                                                    product.margin,
                                                            },
                                                        )}
                                                    {product.below_cost && (
                                                        <Badge
                                                            variant="destructive"
                                                            className="ml-2"
                                                            data-test="below-cost"
                                                        >
                                                            {t(
                                                                'backoffice.products.below_cost',
                                                            )}
                                                        </Badge>
                                                    )}
                                                </Td>
                                            </>
                                        )}
                                        <Td>
                                            <StatusBadge product={product} />
                                        </Td>
                                        <Td className="pr-6 text-right">
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="size-9"
                                                asChild
                                            >
                                                <Link
                                                    href={productRoutes.edit(
                                                        product.id,
                                                    )}
                                                    aria-label={t(
                                                        'backoffice.products.edit_title',
                                                        { name: product.name },
                                                    )}
                                                >
                                                    <Pencil className="size-[1.125rem]" />
                                                </Link>
                                            </Button>
                                        </Td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {/* Footer: entries shown and the pager */}
                    {pagination.total > 0 && (
                        <div
                            className="flex flex-wrap items-center justify-between gap-3 border-t px-6 py-4"
                            data-test="pager"
                        >
                            <span className="text-[0.9375rem] text-muted-foreground">
                                {t('backoffice.products.showing', {
                                    from: pagination.from ?? 0,
                                    to: pagination.to ?? 0,
                                    total: pagination.total,
                                })}
                            </span>
                            {pagination.last_page > 1 && (
                                <Pager
                                    page={pagination.page}
                                    last={pagination.last_page}
                                    onPage={(page) => go({}, page)}
                                />
                            )}
                        </div>
                    )}
                </Card>
            </div>
        </>
    );
}

function Th({
    first = false,
    className,
    children,
}: {
    first?: boolean;
    className?: string;
    children: React.ReactNode;
}) {
    return (
        <th
            className={cn(
                'px-4 py-4 font-medium whitespace-nowrap',
                first && 'pl-6',
                className,
            )}
        >
            {children}
        </th>
    );
}

function Td({
    first = false,
    className,
    children,
}: {
    first?: boolean;
    className?: string;
    children: React.ReactNode;
}) {
    return (
        <td className={cn('px-4 py-3', first && 'pl-6', className)}>
            {children}
        </td>
    );
}

function StatusBadge({ product }: { product: Row }) {
    const { t } = useTrans();

    if (product.archived) {
        return (
            <Badge variant="secondary">
                {t('backoffice.products.archived')}
            </Badge>
        );
    }

    return product.available_for_sale ? (
        <Badge variant="success">{t('backoffice.products.for_sale')}</Badge>
    ) : (
        <Badge variant="warning">{t('backoffice.products.not_for_sale')}</Badge>
    );
}

/** Sneat pager: square page buttons, the current one in primary. */
function Pager({
    page,
    last,
    onPage,
}: {
    page: number;
    last: number;
    onPage: (page: number) => void;
}) {
    const { t } = useTrans();
    const square =
        'flex size-9 items-center justify-center rounded-md text-[0.9375rem] tabular-nums transition-colors disabled:pointer-events-none disabled:opacity-45';

    return (
        <nav
            className="flex items-center gap-1.5"
            aria-label={t('backoffice.products.pages')}
        >
            <button
                type="button"
                className={cn(square, 'bg-secondary hover:bg-primary/16')}
                disabled={page <= 1}
                onClick={() => onPage(page - 1)}
                aria-label={t('backoffice.products.previous')}
            >
                <ChevronLeft className="size-4" />
            </button>
            {pageWindow(page, last).map((p, i) =>
                p === null ? (
                    <span
                        key={`gap-${i}`}
                        className="px-1 text-muted-foreground"
                    >
                        …
                    </span>
                ) : (
                    <button
                        key={p}
                        type="button"
                        className={cn(
                            square,
                            p === page
                                ? 'bg-primary text-primary-foreground shadow-[var(--primary-shadow)]'
                                : 'bg-secondary hover:bg-primary/16 hover:text-primary',
                        )}
                        aria-current={p === page ? 'page' : undefined}
                        aria-label={t('backoffice.products.page', { page: p })}
                        onClick={() => p !== page && onPage(p)}
                    >
                        {p}
                    </button>
                ),
            )}
            <button
                type="button"
                className={cn(square, 'bg-secondary hover:bg-primary/16')}
                disabled={page >= last}
                onClick={() => onPage(page + 1)}
                aria-label={t('backoffice.products.next')}
            >
                <ChevronRight className="size-4" />
            </button>
        </nav>
    );
}

Products.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
