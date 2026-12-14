import { Head, Link, router } from '@inertiajs/react';
import {
    ClipboardList,
    Coins,
    History,
    Package,
    PackageSearch,
    PackageX,
    Plus,
    Search,
    Send,
    SlidersHorizontal,
    TrendingDown,
    TriangleAlert,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import {
    DataTable,
    EmptyRow,
    RowMenu,
    SortTh,
    SummaryFigures,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    useListHref,
    usePageHref,
} from '@/components/data-table';
import type { Figure, Pagination, Sort } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { StockStatusBadge } from '@/components/stock/stock-status';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { create as newProduct } from '@/routes/business/products';
import stockRoutes, { index } from '@/routes/business/stock';
import adjustmentRoutes from '@/routes/business/stock/adjustments';
import orderRoutes from '@/routes/business/stock/orders';

export type StockStatus = 'below_zero' | 'out' | 'low' | null;

type Item = {
    variant_id: string;
    product_id: string;
    name: string;
    category: string | null;
    sku: string;
    unit: string;
    on_hand: string;
    low_stock_at: string | null;
    status: StockStatus;
    last_moved_at: string | null;
    /** Only for people who may see costs; null without a cost. */
    value: string | null;
};

type Filters = {
    store_id: string | null;
    q: string;
    category_id: string | null;
    status: string | null;
};

type Props = {
    items: Item[];
    pagination: Pagination;
    sort: Sort;
    summary: { items: number; low: number; out: number; below_zero: number };
    /** Deferred; only for people who may see costs. */
    stockValue?: { value: string; uncosted: number };
    shops: { id: string; name: string; code: string }[];
    categories: { id: string; name: string }[];
    filters: Filters;
    canAdjust: boolean;
    /** SUP-09: may order from a supplier. */
    canOrder: boolean;
    canSeeCosts: boolean;
    baseCurrency: string;
};

const ALL = 'all';

/**
 * INV-01, INV-05, INV-06, LOC-03, ADR 0027: stock on hand for every item
 * that keeps stock, in one shop or all shops together, with the figures
 * above the list and, for people who may see costs, its value. Laid out
 * like the products list (ADR 0024).
 */
export default function StockLevels({
    items,
    pagination,
    sort,
    summary,
    stockValue,
    shops,
    categories,
    filters,
    canAdjust,
    canOrder,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const [q, setQ] = useState(filters.q);
    const listHref = useListHref();
    const pageHref = usePageHref();

    // A filter change starts again from page 1, keeping the sort and size.
    const go = (next: Partial<Filters>): void =>
        router.get(
            listHref({ ...filters, q, ...next }),
            {},
            { preserveState: true, replace: true },
        );

    const search = (event: FormEvent): void => {
        event.preventDefault();
        go({ q });
    };

    const figures: Figure[] = [
        {
            key: 'items',
            label: t('backoffice.stock.summary.items'),
            value: summary.items,
            icon: Package,
            tone: 'bg-primary/16 text-primary',
        },
        {
            key: 'low',
            label: t('backoffice.stock.summary.low'),
            value: summary.low,
            icon: TrendingDown,
            tone: 'bg-warning/16 text-warning',
        },
        {
            key: 'out',
            label: t('backoffice.stock.summary.out'),
            value: summary.out,
            icon: PackageX,
            tone: 'bg-secondary text-secondary-foreground',
        },
        {
            key: 'below_zero',
            label: t('backoffice.stock.summary.below_zero'),
            value: summary.below_zero,
            icon: TriangleAlert,
            tone: 'bg-destructive/16 text-destructive',
            hint:
                summary.below_zero > 0
                    ? t('backoffice.stock.status_hint.below_zero')
                    : undefined,
        },
    ];

    const filtered =
        filters.q !== '' ||
        filters.category_id !== null ||
        filters.status !== null;
    const columns = 6 + (canSeeCosts ? 1 : 0);

    return (
        <>
            <Head title={t('backoffice.stock.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.stock.title')}
                    description={t('backoffice.stock.description')}
                    hint={t('backoffice.stock.hint')}
                />

                <SummaryFigures figures={figures} />

                {canSeeCosts && (
                    <Card
                        className="flex-row items-center gap-4 px-6 py-4"
                        data-test="stock-value"
                    >
                        <span
                            aria-hidden="true"
                            className="flex size-[2.625rem] shrink-0 items-center justify-center rounded-md bg-success/16 text-success"
                        >
                            <Coins className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <div className="text-[0.9375rem] text-muted-foreground">
                                {t('backoffice.stock.summary.value', {
                                    currency: baseCurrency,
                                })}
                            </div>
                            <div className="text-xl font-medium tabular-nums">
                                {stockValue ? (
                                    stockValue.value
                                ) : (
                                    <Skeleton className="h-7 w-24" />
                                )}
                            </div>
                            <div className="text-[0.8125rem] text-muted-foreground">
                                {stockValue && stockValue.uncosted > 0
                                    ? t('backoffice.stock.summary.uncosted', {
                                          count: stockValue.uncosted,
                                      })
                                    : t('backoffice.stock.summary.value_hint')}
                            </div>
                        </div>
                    </Card>
                )}

                <Card className="gap-0 py-0">
                    {/* Filters */}
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.stock.filters')}
                        </h2>
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {shops.length > 1 && (
                                <Select
                                    value={filters.store_id ?? ALL}
                                    onValueChange={(value) =>
                                        go({
                                            store_id:
                                                value === ALL ? null : value,
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        className="w-full"
                                        aria-label={t('backoffice.stock.shop')}
                                        data-test="filter-shop"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t('backoffice.stock.all_shops')}
                                        </SelectItem>
                                        {shops.map((shop) => (
                                            <SelectItem
                                                key={shop.id}
                                                value={shop.id}
                                            >
                                                {shop.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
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
                                    aria-label={t('backoffice.stock.category')}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('backoffice.stock.all_categories')}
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
                                value={filters.status ?? ALL}
                                onValueChange={(value) =>
                                    go({ status: value === ALL ? null : value })
                                }
                            >
                                <SelectTrigger
                                    className="w-full"
                                    aria-label={t('backoffice.stock.status')}
                                    data-test="filter-status"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('backoffice.stock.any_status')}
                                    </SelectItem>
                                    {(
                                        ['low', 'out', 'below_zero'] as const
                                    ).map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {t(
                                                `backoffice.stock.statuses.${status}`,
                                            )}
                                        </SelectItem>
                                    ))}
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
                                placeholder={t('backoffice.stock.search')}
                                aria-label={t('backoffice.stock.search')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </form>
                        <div className="flex flex-wrap gap-3 sm:ml-auto">
                            <Button variant="secondary" asChild>
                                <Link href={adjustmentRoutes.index()}>
                                    <ClipboardList />
                                    {t('backoffice.stock.adjustments')}
                                </Link>
                            </Button>
                            {canOrder && (
                                <Button
                                    variant="secondary"
                                    asChild
                                    data-test="order-from-supplier"
                                >
                                    <Link
                                        href={orderRoutes.create({
                                            query: filters.store_id
                                                ? { store_id: filters.store_id }
                                                : {},
                                        })}
                                    >
                                        <Send />
                                        {t('backoffice.orders.new')}
                                    </Link>
                                </Button>
                            )}
                            {canAdjust && (
                                <Button asChild data-test="adjust-stock">
                                    <Link href={adjustmentRoutes.create()}>
                                        <SlidersHorizontal />
                                        {t('backoffice.stock.adjust')}
                                    </Link>
                                </Button>
                            )}
                        </div>
                    </div>

                    <DataTable>
                        <TableHead>
                            <SortTh column="name" sort={sort} first>
                                {t('backoffice.stock.columns.item')}
                            </SortTh>
                            <SortTh column="sku" sort={sort}>
                                {t('backoffice.stock.columns.sku')}
                            </SortTh>
                            <SortTh
                                column="on_hand"
                                sort={sort}
                                className="text-right"
                            >
                                {t('backoffice.stock.columns.on_hand')}
                            </SortTh>
                            <Th className="text-right">
                                {t('backoffice.stock.columns.low_at')}
                            </Th>
                            <SortTh column="last_moved" sort={sort}>
                                {t('backoffice.stock.columns.last_moved')}
                            </SortTh>
                            {canSeeCosts && (
                                <Th className="text-right">
                                    {t('backoffice.stock.columns.value', {
                                        currency: baseCurrency,
                                    })}
                                </Th>
                            )}
                            <Th last className="text-right">
                                <span className="sr-only">
                                    {t('backoffice.table.actions')}
                                </span>
                            </Th>
                        </TableHead>
                        <TableBody>
                            {items.length === 0 && (
                                <EmptyRow columns={columns}>
                                    {filtered ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.stock.none_found',
                                            )}
                                            description={t(
                                                'backoffice.stock.none_found_hint',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link href={index()}>
                                                        {t(
                                                            'backoffice.stock.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={PackageSearch}
                                            title={t('backoffice.stock.none')}
                                            description={t(
                                                'backoffice.stock.none_hint',
                                            )}
                                            action={
                                                <Button asChild>
                                                    <Link href={newProduct()}>
                                                        <Plus />
                                                        {t(
                                                            'backoffice.stock.add_product',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {items.map((item) => (
                                <TableRow
                                    key={item.variant_id}
                                    data-test="stock-row"
                                >
                                    <Td first>
                                        <Link
                                            href={stockRoutes.show(
                                                item.variant_id,
                                            )}
                                            className="font-medium text-foreground hover:text-primary"
                                        >
                                            {item.name}
                                        </Link>
                                        {item.category && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {item.category}
                                            </div>
                                        )}
                                    </Td>
                                    <Td>
                                        <span className="font-mono text-[0.8125rem] whitespace-nowrap">
                                            {item.sku}
                                        </span>
                                    </Td>
                                    <Td className="text-right whitespace-nowrap tabular-nums">
                                        <div className="flex items-center justify-end gap-2">
                                            <StockStatusBadge
                                                status={item.status}
                                            />
                                            <span
                                                className={
                                                    item.status === 'below_zero'
                                                        ? 'font-medium text-destructive'
                                                        : 'font-medium'
                                                }
                                            >
                                                {item.on_hand}
                                            </span>
                                        </div>
                                        {item.unit !== 'each' && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {item.unit}
                                            </div>
                                        )}
                                    </Td>
                                    <Td className="text-right text-muted-foreground tabular-nums">
                                        {item.low_stock_at ?? '—'}
                                    </Td>
                                    <Td className="whitespace-nowrap text-muted-foreground">
                                        {item.last_moved_at
                                            ? formatMoment(item.last_moved_at)
                                            : t('backoffice.stock.never_moved')}
                                    </Td>
                                    {canSeeCosts && (
                                        <Td className="text-right tabular-nums">
                                            {item.value ?? (
                                                <span className="text-[0.8125rem] text-muted-foreground">
                                                    {t(
                                                        'backoffice.stock.no_cost',
                                                    )}
                                                </span>
                                            )}
                                        </Td>
                                    )}
                                    <Td last className="text-right">
                                        <div className="flex justify-end">
                                            <RowMenu
                                                label={t(
                                                    'backoffice.table.more_actions',
                                                    { name: item.name },
                                                )}
                                                test={`menu-${item.variant_id}`}
                                            >
                                                <DropdownMenuItem asChild>
                                                    <Link
                                                        href={stockRoutes.show(
                                                            item.variant_id,
                                                        )}
                                                    >
                                                        <History />
                                                        {t(
                                                            'backoffice.stock.history',
                                                        )}
                                                    </Link>
                                                </DropdownMenuItem>
                                                {canAdjust && (
                                                    <DropdownMenuItem asChild>
                                                        <Link
                                                            href={adjustmentRoutes.create(
                                                                {
                                                                    query: {
                                                                        variant_id:
                                                                            item.variant_id,
                                                                    },
                                                                },
                                                            )}
                                                        >
                                                            <SlidersHorizontal />
                                                            {t(
                                                                'backoffice.stock.adjust',
                                                            )}
                                                        </Link>
                                                    </DropdownMenuItem>
                                                )}
                                            </RowMenu>
                                        </div>
                                    </Td>
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>

                    <TableFooter
                        pagination={pagination}
                        href={pageHref}
                        sizes
                    />
                </Card>
            </div>
        </>
    );
}

StockLevels.layout = {
    breadcrumbs: [{ title: 'backoffice.stock.title', href: index() }],
};
