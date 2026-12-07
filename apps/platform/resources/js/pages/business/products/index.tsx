import { Head, Link, router } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';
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
import productRoutes, { index } from '@/routes/business/products';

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

type Props = {
    products: Row[];
    categories: { id: string; name: string; archived: boolean }[];
    filters: { q: string; category_id: string | null; archived: boolean };
    canSeeCosts: boolean;
    baseCurrency: string;
};

const ALL = 'all';

/**
 * PRD-01, ADR 0017: the products, with the Retail price, and for people who
 * may see costs the cost, the margin and a below-cost warning.
 */
export default function Products({
    products,
    categories,
    filters,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const [q, setQ] = useState(filters.q);

    const go = (next: Partial<Props['filters']>): void => {
        const merged = { ...filters, q, ...next };
        router.get(
            index.url({
                query: {
                    ...(merged.q ? { q: merged.q } : {}),
                    ...(merged.category_id
                        ? { category_id: merged.category_id }
                        : {}),
                    ...(merged.archived ? { archived: 1 } : {}),
                },
            }),
            {},
            { preserveState: true, replace: true },
        );
    };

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
                    <Button asChild data-test="add-product">
                        <Link href={productRoutes.create()}>
                            <Plus />
                            {t('backoffice.products.add')}
                        </Link>
                    </Button>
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
            </div>
        </>
    );
}

Products.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
