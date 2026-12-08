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
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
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

/**
 * PRD-01, ADR 0017: the products, with the Retail price, and for people who
 * may see costs the cost, the margin and a below-cost warning. Pages of 50;
 * products ticked on a page, or every product matching the filters, can be
 * bulk edited (PRD-14, ADR 0021).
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

    return (
        <>
            <Head title={t('backoffice.products.title')} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('backoffice.products.title')}
                        description={t('backoffice.products.description')}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="outline"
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

                <div className="flex flex-wrap items-center gap-3">
                    <form
                        onSubmit={search}
                        className="relative min-w-60 flex-1"
                    >
                        <Search className="absolute top-2.5 left-2.5 size-4 text-muted-foreground" />
                        <Input
                            type="search"
                            className="pl-8"
                            placeholder={t('backoffice.products.search')}
                            aria-label={t('backoffice.products.search')}
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                    </form>
                    <Select
                        value={filters.category_id ?? ALL}
                        onValueChange={(value) =>
                            go({ category_id: value === ALL ? null : value })
                        }
                    >
                        <SelectTrigger
                            className="w-48"
                            aria-label={t('backoffice.products.category')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                {t('backoffice.products.all_categories')}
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
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="show-archived"
                            checked={filters.archived}
                            onCheckedChange={(checked) =>
                                go({ archived: checked === true })
                            }
                        />
                        <Label htmlFor="show-archived">
                            {t('backoffice.products.show_archived')}
                        </Label>
                    </div>
                </div>

                {selectable && pagination.total > 0 && (
                    <div
                        className="flex flex-wrap items-center gap-3 rounded-md border bg-muted/30 px-4 py-2 text-sm"
                        data-test="bulk-bar"
                    >
                        {chosen.length > 0 ? (
                            <>
                                <span>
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
                                        ...(filters.q ? { q: filters.q } : {}),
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

                {products.length === 0 ? (
                    <p className="rounded-md border border-dashed p-6 text-sm text-muted-foreground">
                        {filtered
                            ? t('backoffice.products.none_found')
                            : t('backoffice.products.none')}
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-md border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-left text-muted-foreground">
                                <tr>
                                    {selectable && (
                                        <th className="w-10 px-4 py-2">
                                            <Checkbox
                                                aria-label={t(
                                                    'backoffice.products.choose_page',
                                                )}
                                                checked={allOnPage}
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
                                    <th className="px-4 py-2 font-medium">
                                        {t('backoffice.products.name')}
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        {t('backoffice.products.sku')}
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        {t('backoffice.products.price')} (
                                        {baseCurrency})
                                    </th>
                                    {canSeeCosts && (
                                        <>
                                            <th className="px-4 py-2 text-right font-medium">
                                                {t('backoffice.products.cost')}
                                            </th>
                                            <th className="px-4 py-2 text-right font-medium">
                                                {t(
                                                    'backoffice.products.margin',
                                                )}
                                            </th>
                                        </>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {products.map((product) => (
                                    <tr
                                        key={product.id}
                                        className="hover:bg-muted/30"
                                        data-test="product-row"
                                    >
                                        {selectable && (
                                            <td className="px-4 py-2">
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
                                        <td className="px-4 py-2">
                                            <Link
                                                href={productRoutes.edit(
                                                    product.id,
                                                )}
                                                className="font-medium underline-offset-4 hover:underline"
                                            >
                                                {product.name}
                                            </Link>
                                            <div className="flex flex-wrap items-center gap-1 text-xs text-muted-foreground">
                                                {product.category && (
                                                    <span>
                                                        {product.category}
                                                    </span>
                                                )}
                                                {product.variants > 1 && (
                                                    <span>
                                                        {t(
                                                            'backoffice.products.variants',
                                                            {
                                                                count: product.variants,
                                                            },
                                                        )}
                                                    </span>
                                                )}
                                                {product.packs > 0 && (
                                                    <span>
                                                        {t(
                                                            'backoffice.products.packs_count',
                                                            {
                                                                count: product.packs,
                                                            },
                                                        )}
                                                    </span>
                                                )}
                                                {!product.available_for_sale && (
                                                    <Badge variant="outline">
                                                        {t(
                                                            'backoffice.products.not_for_sale',
                                                        )}
                                                    </Badge>
                                                )}
                                                {product.archived && (
                                                    <Badge variant="outline">
                                                        {t(
                                                            'backoffice.products.archived',
                                                        )}
                                                    </Badge>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2 font-mono text-xs">
                                            {product.sku}
                                            {product.barcode && (
                                                <div className="text-muted-foreground">
                                                    {product.barcode}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2 text-right tabular-nums">
                                            {product.price}
                                            {product.price !== null &&
                                                product.unit !== null &&
                                                product.unit !== 'each' && (
                                                    <div className="text-xs text-muted-foreground">
                                                        {t(
                                                            'backoffice.products.per_unit',
                                                            {
                                                                unit: product.unit,
                                                            },
                                                        )}
                                                    </div>
                                                )}
                                        </td>
                                        {canSeeCosts && (
                                            <>
                                                <td className="px-4 py-2 text-right tabular-nums">
                                                    {product.cost ?? (
                                                        <span className="text-muted-foreground">
                                                            {t(
                                                                'backoffice.products.no_cost',
                                                            )}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-2 text-right tabular-nums">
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
                                                </td>
                                            </>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {pagination.last_page > 1 && (
                    <div
                        className="flex flex-wrap items-center justify-between gap-3 text-sm"
                        data-test="pager"
                    >
                        <span className="text-muted-foreground">
                            {t('backoffice.products.showing', {
                                from: pagination.from ?? 0,
                                to: pagination.to ?? 0,
                                total: pagination.total,
                            })}
                        </span>
                        <div className="flex items-center gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={pagination.page <= 1}
                                onClick={() => go({}, pagination.page - 1)}
                            >
                                <ChevronLeft />
                                {t('backoffice.products.previous')}
                            </Button>
                            <span className="tabular-nums">
                                {t('backoffice.products.page_of', {
                                    page: pagination.page,
                                    pages: pagination.last_page,
                                })}
                            </span>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={
                                    pagination.page >= pagination.last_page
                                }
                                onClick={() => go({}, pagination.page + 1)}
                            >
                                {t('backoffice.products.next')}
                                <ChevronRight />
                            </Button>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

Products.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
