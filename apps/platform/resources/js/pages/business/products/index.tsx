import { Head, Link, router } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    Download,
    Package,
    PackageX,
    SquarePen,
    Plus,
    Search,
    TrendingDown,
    Upload,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import {
    EmptyRow,
    RowMenu,
    SortTh,
    SummaryFigures,
    TableFooter,
    TableRow,
    Td,
    Th,
    Thumb,
    useListHref,
    usePageHref,
} from '@/components/data-table';
import type { Figure, Pagination, Sort } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
import productRoutes, {
    bulk,
    exportMethod,
    index,
} from '@/routes/business/products';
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
    /** The first photo's 200 px thumbnail (ADR 0020). */
    thumb_url: string | null;
};

type Props = {
    products: Row[];
    pagination: Pagination;
    sort: Sort;
    /** The business's products in figures, whatever the filters. */
    summary: { products: number; not_for_sale: number; archived: number };
    /** Deferred; only for people who may see costs. */
    belowCost?: number;
    categories: { id: string; name: string; archived: boolean }[];
    filters: { q: string; category_id: string | null; archived: boolean };
    canSeeCosts: boolean;
    baseCurrency: string;
};

const ALL = 'all';
const ACTIVE = 'active';
const ARCHIVED = 'archived';

/**
 * PRD-01, ADR 0017: the products, with the Retail price, and for people who
 * may see costs the cost, the margin and a below-cost warning. Pages of 50
 * (or the chosen size), sorted on the server; products ticked on a page, or
 * every product matching the filters, can be bulk edited (PRD-14, ADR 0021)
 * or downloaded as a CSV (ADR 0024). Laid out like Sneat's list tables: the
 * figures, then one card with filters, a toolbar, the table and the pager.
 */
export default function Products({
    products,
    pagination,
    sort,
    summary,
    belowCost,
    categories,
    filters,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const [q, setQ] = useState(filters.q);
    const [chosen, setChosen] = useState<string[]>([]);
    const listHref = useListHref();
    const pageHref = usePageHref();

    // A filter change starts again from page 1, keeping the sort and size.
    const go = (next: Partial<Props['filters']>): void => {
        const merged = { ...filters, q, ...next };
        setChosen([]);
        router.get(
            listHref({
                q: merged.q,
                category_id: merged.category_id,
                archived: merged.archived ? 1 : null,
            }),
            {},
            { preserveState: true, replace: true },
        );
    };

    const figures: Figure[] = [
        {
            key: 'products',
            label: t('backoffice.products.summary.products'),
            value: summary.products,
            icon: Package,
            tone: 'bg-primary/16 text-primary',
        },
        {
            key: 'not_for_sale',
            label: t('backoffice.products.summary.not_for_sale'),
            value: summary.not_for_sale,
            icon: PackageX,
            tone: 'bg-warning/16 text-warning',
        },
        ...(canSeeCosts
            ? [
                  {
                      key: 'below_cost',
                      label: t('backoffice.products.summary.below_cost'),
                      value: belowCost ?? null,
                      icon: TrendingDown,
                      tone: 'bg-destructive/16 text-destructive',
                  },
              ]
            : []),
        {
            key: 'archived',
            label: t('backoffice.products.summary.archived'),
            value: summary.archived,
            icon: Archive,
            tone: 'bg-secondary text-secondary-foreground',
        },
    ];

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
    // Product, category, SKU, price, status and actions, plus the optional columns.
    const columns = 6 + (selectable ? 1 : 0) + (canSeeCosts ? 2 : 0);
    // The CSV has what the list shows: the same filters and order.
    const exportUrl = exportMethod.url({
        query: {
            ...(filters.q ? { q: filters.q } : {}),
            ...(filters.category_id
                ? { category_id: filters.category_id }
                : {}),
            ...(filters.archived ? { archived: 1 } : {}),
            sort: sort.key,
            direction: sort.direction,
        },
    });

    return (
        <>
            <Head title={t('backoffice.products.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.products.title')}
                    description={t('backoffice.products.description')}
                    hint={t('backoffice.products.terms_hint')}
                />

                <SummaryFigures figures={figures} />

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
                            {pagination.total > 0 && (
                                <Button
                                    variant="secondary"
                                    asChild
                                    data-test="export-products"
                                >
                                    <a href={exportUrl} download>
                                        <Download />
                                        {t('backoffice.products.export')}
                                    </a>
                                </Button>
                            )}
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
                                            <SquarePen />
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
                    <div className="@container overflow-x-auto">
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
                                    <SortTh
                                        column="name"
                                        sort={sort}
                                        first={!selectable}
                                    >
                                        {t('backoffice.products.details')}
                                    </SortTh>
                                    <SortTh column="category" sort={sort}>
                                        {t('backoffice.products.category')}
                                    </SortTh>
                                    <SortTh column="sku" sort={sort}>
                                        {t('backoffice.products.sku')}
                                    </SortTh>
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
                                    <SortTh column="status" sort={sort}>
                                        {t('backoffice.products.status')}
                                    </SortTh>
                                    <Th className="pr-6 text-right">
                                        <span className="sr-only">
                                            {t('backoffice.table.actions')}
                                        </span>
                                    </Th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {products.length === 0 && (
                                    <EmptyRow columns={columns}>
                                        {filtered ? (
                                            <EmptyState
                                                icon={Search}
                                                tone="bg-secondary text-secondary-foreground"
                                                title={t(
                                                    'backoffice.products.none_found',
                                                )}
                                                description={t(
                                                    'backoffice.products.none_found_hint',
                                                )}
                                                action={
                                                    <Button
                                                        variant="outline"
                                                        asChild
                                                    >
                                                        <Link href={index()}>
                                                            {t(
                                                                'backoffice.products.show_all',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                }
                                            />
                                        ) : (
                                            <EmptyState
                                                icon={Package}
                                                title={t(
                                                    'backoffice.products.none',
                                                )}
                                                description={t(
                                                    'backoffice.products.none_hint',
                                                )}
                                                action={
                                                    <div className="flex flex-wrap justify-center gap-3">
                                                        <Button asChild>
                                                            <Link
                                                                href={productRoutes.create()}
                                                            >
                                                                <Plus />
                                                                {t(
                                                                    'backoffice.products.add',
                                                                )}
                                                            </Link>
                                                        </Button>
                                                        <Button
                                                            variant="outline"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={importRoutes.index()}
                                                            >
                                                                <Upload />
                                                                {t(
                                                                    'backoffice.products.import_instead',
                                                                )}
                                                            </Link>
                                                        </Button>
                                                    </div>
                                                }
                                            />
                                        )}
                                    </EmptyRow>
                                )}
                                {products.map((product) => (
                                    <TableRow
                                        key={product.id}
                                        chosen={chosen.includes(product.id)}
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
                                                <Thumb
                                                    src={product.thumb_url}
                                                    id={product.id}
                                                    name={product.name}
                                                />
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
                                            {product.category ?? (
                                                <span className="text-muted-foreground">
                                                    {t(
                                                        'backoffice.products.no_category',
                                                    )}
                                                </span>
                                            )}
                                        </Td>
                                        <Td>
                                            <span className="font-mono text-[0.8125rem] whitespace-nowrap">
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
                                            <div className="flex justify-end">
                                                <ProductMenu
                                                    product={product}
                                                />
                                            </div>
                                        </Td>
                                    </TableRow>
                                ))}
                            </tbody>
                        </table>
                    </div>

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

/** The row's "⋮" menu: archive, or restore an archived product. */
function ProductMenu({ product }: { product: Row }) {
    const { t } = useTrans();
    const [asking, setAsking] = useState(false);

    return (
        <>
            <RowMenu
                label={t('backoffice.table.more_actions', {
                    name: product.name,
                })}
                test={`menu-${product.id}`}
            >
                <DropdownMenuItem asChild>
                    <Link href={productRoutes.edit(product.id)}>
                        <SquarePen />
                        {t('backoffice.common.edit')}
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => setAsking(true)}>
                    {product.archived ? <ArchiveRestore /> : <Archive />}
                    {product.archived
                        ? t('backoffice.products.restore')
                        : t('backoffice.products.archive')}
                </DropdownMenuItem>
            </RowMenu>
            {product.archived ? (
                <ConfirmAction
                    url={productRoutes.restore.url(product.id)}
                    open={asking}
                    onOpenChange={setAsking}
                    tone="default"
                    title={t('backoffice.products.restore_title', {
                        name: product.name,
                    })}
                    description={t('backoffice.products.restore_description')}
                    confirmLabel={t('backoffice.products.restore')}
                    errorKey="product"
                />
            ) : (
                <ConfirmAction
                    url={productRoutes.archive.url(product.id)}
                    open={asking}
                    onOpenChange={setAsking}
                    title={t('backoffice.products.archive_title', {
                        name: product.name,
                    })}
                    description={t('backoffice.products.archive_description')}
                    confirmLabel={t('backoffice.products.archive')}
                    errorKey="product"
                />
            )}
        </>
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

Products.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
