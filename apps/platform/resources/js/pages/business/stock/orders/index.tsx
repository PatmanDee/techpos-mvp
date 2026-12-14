import { Head, Link, router } from '@inertiajs/react';
import { MessageCircle, Search, Send } from 'lucide-react';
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
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { index as stockIndex } from '@/routes/business/stock';
import orders from '@/routes/business/stock/orders';

type Order = {
    id: string;
    number: string;
    at: string;
    shop: string | null;
    supplier: string | null;
    lines: number;
    by: string | null;
    /** The numbers of the deliveries received against it. */
    received: string[];
};

type Filters = { store_id: string | null; supplier_id: string | null };

type Props = {
    orders: Order[];
    pagination: Pagination;
    filters: Filters;
    shops: { id: string; name: string; code: string }[];
    suppliers: { id: string; name: string }[];
    canOrder: boolean;
};

const ALL = 'all';

/**
 * SUP-09, ADR 0028 part 10: every order sent to a supplier, newest first, by
 * shop and supplier, with the deliveries received against each.
 */
export default function SupplierOrders({
    orders: list,
    pagination,
    filters,
    shops,
    suppliers,
    canOrder,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = filters.store_id !== null || filters.supplier_id !== null;
    const severalShops = shops.length > 1;
    const columns = 6 + (severalShops ? 1 : 0);

    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref({ ...filters, ...changes }),
            {},
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('backoffice.orders.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.orders.title')}
                    description={t('backoffice.orders.description')}
                />

                <Card className="gap-0 py-0">
                    <div className="flex flex-wrap items-center gap-3 px-6 py-4">
                        {severalShops && (
                            <Select
                                value={filters.store_id ?? ALL}
                                onValueChange={(value) =>
                                    go({
                                        store_id: value === ALL ? null : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-full sm:w-56"
                                    aria-label={t('backoffice.stock.shop')}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('backoffice.orders.all_shops')}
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
                        {suppliers.length > 0 && (
                            <Select
                                value={filters.supplier_id ?? ALL}
                                onValueChange={(value) =>
                                    go({
                                        supplier_id:
                                            value === ALL ? null : value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-full sm:w-56"
                                    aria-label={t(
                                        'backoffice.orders.columns.supplier',
                                    )}
                                    data-test="filter-supplier"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('backoffice.orders.all_suppliers')}
                                    </SelectItem>
                                    {suppliers.map((supplier) => (
                                        <SelectItem
                                            key={supplier.id}
                                            value={supplier.id}
                                        >
                                            {supplier.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        {canOrder && (
                            <Button
                                asChild
                                className="sm:ml-auto"
                                data-test="new-order"
                            >
                                <Link href={orders.create()}>
                                    <Send />
                                    {t('backoffice.orders.new')}
                                </Link>
                            </Button>
                        )}
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.orders.columns.number')}
                            </Th>
                            <Th>{t('backoffice.orders.columns.when')}</Th>
                            <Th>{t('backoffice.orders.columns.supplier')}</Th>
                            {severalShops && (
                                <Th>{t('backoffice.orders.columns.shop')}</Th>
                            )}
                            <Th className="text-right">
                                {t('backoffice.orders.columns.items')}
                            </Th>
                            <Th>{t('backoffice.orders.columns.who')}</Th>
                            <Th last>
                                {t('backoffice.orders.columns.received')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={columns}>
                                    {filtered ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.orders.none_found',
                                            )}
                                            description={t(
                                                'backoffice.stock.none_found_hint',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link href={orders.index()}>
                                                        {t(
                                                            'backoffice.orders.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={MessageCircle}
                                            title={t('backoffice.orders.none')}
                                            description={t(
                                                'backoffice.orders.none_hint',
                                            )}
                                            action={
                                                canOrder ? (
                                                    <Button asChild>
                                                        <Link
                                                            href={orders.create()}
                                                        >
                                                            <Send />
                                                            {t(
                                                                'backoffice.orders.new',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                ) : undefined
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {list.map((order) => (
                                <TableRow key={order.id} data-test="order-row">
                                    <Td first className="whitespace-nowrap">
                                        <Link
                                            href={orders.show(order.id)}
                                            className="font-mono font-medium text-foreground hover:text-primary"
                                        >
                                            {order.number}
                                        </Link>
                                    </Td>
                                    <Td className="whitespace-nowrap text-muted-foreground">
                                        <time dateTime={order.at}>
                                            {formatMoment(order.at)}
                                        </time>
                                    </Td>
                                    <Td>{order.supplier ?? '—'}</Td>
                                    {severalShops && <Td>{order.shop}</Td>}
                                    <Td className="text-right tabular-nums">
                                        {t('backoffice.orders.items_count', {
                                            count: order.lines,
                                        })}
                                    </Td>
                                    <Td className="whitespace-nowrap">
                                        {order.by ?? '—'}
                                    </Td>
                                    <Td last className="whitespace-nowrap">
                                        {order.received.length === 0 ? (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'backoffice.orders.not_received',
                                                )}
                                            </span>
                                        ) : (
                                            <span className="font-mono">
                                                {order.received.join(', ')}
                                            </span>
                                        )}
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

SupplierOrders.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.orders.title', href: orders.index() },
    ],
};
