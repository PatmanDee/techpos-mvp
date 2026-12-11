import { Head, Link, router } from '@inertiajs/react';
import { SquarePen, SlidersHorizontal } from 'lucide-react';
import {
    DataTable,
    EmptyRow,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    useListHref,
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import Heading from '@/components/heading';
import { signed, StockStatusBadge } from '@/components/stock/stock-status';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DatePicker } from '@/components/ui/date-picker';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { cn } from '@/lib/utils';
import productRoutes from '@/routes/business/products';
import { index as stockIndex } from '@/routes/business/stock';
import adjustmentRoutes from '@/routes/business/stock/adjustments';
import receiptRoutes from '@/routes/business/stock/receipts';
import type { StockStatus } from './index';

type Movement = {
    id: string;
    at: string;
    type: 'sale' | 'refund' | 'void' | 'adjustment' | 'goods_receipt';
    reason: string | null;
    shop: string | null;
    by: string | null;
    change: string;
    receipt: string | null;
    adjustment_id: string | null;
    /** The delivery, and its number (GRV-000012), for goods received. */
    goods_receipt_id: string | null;
    goods_receipt: string | null;
    note: string | null;
};

type Filters = {
    store_id: string | null;
    type: string | null;
    person: string | null;
    from: string | null;
    to: string | null;
};

type Props = {
    item: {
        variant_id: string;
        product_id: string;
        name: string;
        sku: string;
        unit: string;
        track_stock: boolean;
        low_stock_at: string | null;
        archived: boolean;
    };
    levels: {
        id: string;
        name: string;
        code: string;
        on_hand: string;
        status: StockStatus;
        last_moved_at: string | null;
    }[];
    total: string;
    /** At cost, stock above zero only; null without costs or a cost. */
    value: string | null;
    movements: Movement[];
    pagination: Pagination;
    filters: Filters;
    types: string[];
    people: { id: string; name: string }[];
    canAdjust: boolean;
    canSeeCosts: boolean;
    baseCurrency: string;
};

const ALL = 'all';

/**
 * INV-01, INV-08, LOC-03, ADR 0027: one item's stock in each shop, and
 * every movement of it, newest first, filtered by shop, type, person and
 * dates (days in Harare). Movements are never edited.
 */
export default function StockItem({
    item,
    levels,
    total,
    value,
    movements,
    pagination,
    filters,
    types,
    people,
    canAdjust,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const severalShops = levels.length > 1;
    const filtered = Object.values(filters).some((value) => value !== null);

    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref(changes),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const what = (movement: Movement): string => {
        const type = t(`backoffice.stock.item.types.${movement.type}`);

        if (movement.type === 'goods_receipt') {
            const reason = t(
                `backoffice.stock.item.receipt_reasons.${movement.reason ?? 'received'}`,
            );

            return movement.goods_receipt
                ? `${reason}: ${movement.goods_receipt}`
                : reason;
        }

        if (movement.type === 'adjustment' && movement.reason) {
            return `${type}: ${t(`backoffice.stock.reasons.${movement.reason}`)}`;
        }

        return type;
    };

    return (
        <>
            <Head title={item.name} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={item.name}
                        description={t('backoffice.stock.item.sku_unit', {
                            sku: item.sku,
                            unit: item.unit,
                        })}
                    />
                    <div className="flex flex-wrap gap-3">
                        <Button variant="secondary" asChild>
                            <Link href={productRoutes.edit(item.product_id)}>
                                <SquarePen />
                                {t('backoffice.stock.item.edit_product')}
                            </Link>
                        </Button>
                        {canAdjust && item.track_stock && !item.archived && (
                            <Button asChild data-test="adjust-item">
                                <Link
                                    href={adjustmentRoutes.create({
                                        query: { variant_id: item.variant_id },
                                    })}
                                >
                                    <SlidersHorizontal />
                                    {t('backoffice.stock.adjust')}
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                {(!item.track_stock || item.archived) && (
                    <Alert>
                        <AlertDescription>
                            {item.archived
                                ? t('backoffice.stock.item.archived')
                                : t('backoffice.stock.item.not_tracked')}
                        </AlertDescription>
                    </Alert>
                )}

                <Card className="gap-0 py-0">
                    <h2 className="p-6 text-lg font-medium">
                        {t('backoffice.stock.item.by_shop')}
                    </h2>
                    <DataTable>
                        <TableHead>
                            <Th first>{t('backoffice.stock.shop')}</Th>
                            <Th className="text-right">
                                {t('backoffice.stock.columns.on_hand')}
                            </Th>
                            <Th last>
                                {t('backoffice.stock.columns.last_moved')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {levels.map((level) => (
                                <TableRow key={level.id} data-test="level-row">
                                    <Td first>{level.name}</Td>
                                    <Td className="text-right tabular-nums">
                                        <div className="flex items-center justify-end gap-2">
                                            <StockStatusBadge
                                                status={level.status}
                                            />
                                            <span className="font-medium">
                                                {level.on_hand}
                                            </span>
                                        </div>
                                    </Td>
                                    <Td
                                        last
                                        className="whitespace-nowrap text-muted-foreground"
                                    >
                                        {level.last_moved_at
                                            ? formatMoment(level.last_moved_at)
                                            : t('backoffice.stock.never_moved')}
                                    </Td>
                                </TableRow>
                            ))}
                            {severalShops && (
                                <TableRow>
                                    <Td first className="font-medium">
                                        {t('backoffice.stock.item.total')}
                                    </Td>
                                    <Td className="text-right font-medium tabular-nums">
                                        {total}
                                    </Td>
                                    <Td last />
                                </TableRow>
                            )}
                        </TableBody>
                    </DataTable>
                    {value !== null && (
                        <p
                            className="border-t px-6 py-4 text-[0.9375rem] text-muted-foreground"
                            data-test="item-value"
                        >
                            {t('backoffice.stock.item.value', {
                                currency: baseCurrency,
                                value,
                            })}
                        </p>
                    )}
                </Card>

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <div className="space-y-1">
                            <h2 className="text-lg font-medium">
                                {t('backoffice.stock.item.movements')}
                            </h2>
                            <p className="text-[0.9375rem] text-muted-foreground">
                                {t('backoffice.stock.item.movements_hint')}
                            </p>
                        </div>
                        <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-[repeat(3,1fr)_10rem_10rem_auto]">
                            {severalShops && (
                                <div className="grid gap-2">
                                    <Label htmlFor="movement-shop">
                                        {t('backoffice.stock.shop')}
                                    </Label>
                                    <Select
                                        value={filters.store_id ?? ALL}
                                        onValueChange={(v) =>
                                            go({
                                                store_id: v === ALL ? null : v,
                                            })
                                        }
                                    >
                                        <SelectTrigger
                                            id="movement-shop"
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={ALL}>
                                                {t(
                                                    'backoffice.stock.all_shops',
                                                )}
                                            </SelectItem>
                                            {levels.map((shop) => (
                                                <SelectItem
                                                    key={shop.id}
                                                    value={shop.id}
                                                >
                                                    {shop.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="movement-type">
                                    {t('backoffice.stock.item.type')}
                                </Label>
                                <Select
                                    value={filters.type ?? ALL}
                                    onValueChange={(v) =>
                                        go({ type: v === ALL ? null : v })
                                    }
                                >
                                    <SelectTrigger
                                        id="movement-type"
                                        className="w-full"
                                        data-test="filter-type"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t(
                                                'backoffice.stock.item.all_types',
                                            )}
                                        </SelectItem>
                                        {types.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {t(
                                                    `backoffice.stock.item.types.${type}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="movement-person">
                                    {t('backoffice.stock.item.person')}
                                </Label>
                                <Select
                                    value={filters.person ?? ALL}
                                    onValueChange={(v) =>
                                        go({ person: v === ALL ? null : v })
                                    }
                                >
                                    <SelectTrigger
                                        id="movement-person"
                                        className="w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t(
                                                'backoffice.stock.item.everyone',
                                            )}
                                        </SelectItem>
                                        {people.map((person) => (
                                            <SelectItem
                                                key={person.id}
                                                value={person.id}
                                            >
                                                {person.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="movement-from">
                                    {t('backoffice.stock.item.from')}
                                </Label>
                                <DatePicker
                                    id="movement-from"
                                    value={filters.from}
                                    max={filters.to}
                                    onChange={(day) => go({ from: day })}
                                    test="filter-from"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="movement-to">
                                    {t('backoffice.stock.item.to')}
                                </Label>
                                <DatePicker
                                    id="movement-to"
                                    value={filters.to}
                                    min={filters.from}
                                    onChange={(day) => go({ to: day })}
                                    test="filter-to"
                                />
                            </div>
                            {filtered && (
                                <Button
                                    variant="ghost"
                                    onClick={() =>
                                        go({
                                            store_id: null,
                                            type: null,
                                            person: null,
                                            from: null,
                                            to: null,
                                        })
                                    }
                                >
                                    {t('backoffice.stock.item.clear')}
                                </Button>
                            )}
                        </div>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.stock.item.columns.when')}
                            </Th>
                            <Th>{t('backoffice.stock.item.columns.what')}</Th>
                            {severalShops && (
                                <Th>
                                    {t('backoffice.stock.item.columns.shop')}
                                </Th>
                            )}
                            <Th>{t('backoffice.stock.item.columns.who')}</Th>
                            <Th last className="text-right">
                                {t('backoffice.stock.item.columns.change')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {movements.length === 0 && (
                                <EmptyRow columns={severalShops ? 5 : 4}>
                                    {filtered
                                        ? t('backoffice.stock.item.none_found')
                                        : t('backoffice.stock.item.none')}
                                </EmptyRow>
                            )}
                            {movements.map((movement) => (
                                <TableRow
                                    key={movement.id}
                                    data-test="movement-row"
                                >
                                    <Td
                                        first
                                        className="whitespace-nowrap text-muted-foreground"
                                    >
                                        <time dateTime={movement.at}>
                                            {formatMoment(movement.at)}
                                        </time>
                                    </Td>
                                    <Td>
                                        {movement.adjustment_id ? (
                                            <Link
                                                href={adjustmentRoutes.show(
                                                    movement.adjustment_id,
                                                )}
                                                className="font-medium text-foreground hover:text-primary"
                                            >
                                                {what(movement)}
                                            </Link>
                                        ) : movement.goods_receipt_id ? (
                                            <Link
                                                href={receiptRoutes.show(
                                                    movement.goods_receipt_id,
                                                )}
                                                className="font-medium text-foreground hover:text-primary"
                                                data-test="movement-receipt"
                                            >
                                                {what(movement)}
                                            </Link>
                                        ) : (
                                            <span className="font-medium">
                                                {what(movement)}
                                            </span>
                                        )}
                                        {(movement.receipt ||
                                            movement.note) && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {movement.receipt
                                                    ? t(
                                                          movement.type ===
                                                              'void'
                                                              ? 'backoffice.stock.item.void_of'
                                                              : 'backoffice.stock.item.receipt',
                                                          {
                                                              receipt:
                                                                  movement.receipt,
                                                          },
                                                      )
                                                    : movement.note}
                                            </div>
                                        )}
                                    </Td>
                                    {severalShops && <Td>{movement.shop}</Td>}
                                    <Td className="whitespace-nowrap">
                                        {movement.by ?? '—'}
                                    </Td>
                                    <Td
                                        last
                                        className={cn(
                                            'text-right font-medium tabular-nums',
                                            movement.change.startsWith('-')
                                                ? 'text-destructive'
                                                : 'text-success',
                                        )}
                                    >
                                        {signed(movement.change)}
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

StockItem.layout = {
    breadcrumbs: [{ title: 'backoffice.stock.title', href: stockIndex() }],
};
