import { Head, Link, router } from '@inertiajs/react';
import { PackagePlus, Search, Truck } from 'lucide-react';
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
import { Badge } from '@/components/ui/badge';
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
import receipts from '@/routes/business/stock/receipts';

type Receipt = {
    id: string;
    number: string;
    at: string;
    shop: string | null;
    supplier: string | null;
    supplier_invoice: string | null;
    currency: string;
    /** Only for people who may see costs. */
    total: string | null;
    lines: number;
    by: string | null;
    /** The number of the receipt this one reverses lines of. */
    reverses: string | null;
};

type Filters = { store_id: string | null; supplier_id: string | null };

type Props = {
    receipts: Receipt[];
    pagination: Pagination;
    filters: Filters;
    shops: { id: string; name: string; code: string }[];
    suppliers: { id: string; name: string }[];
    canReceive: boolean;
    canSeeCosts: boolean;
};

const ALL = 'all';

/**
 * SUP-03, ADR 0028: every delivery received, newest first, by shop and
 * supplier. Deliveries are kept for good; reversals are listed with the
 * receipt they reverse.
 */
export default function GoodsReceived({
    receipts: list,
    pagination,
    filters,
    shops,
    suppliers,
    canReceive,
    canSeeCosts,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = filters.store_id !== null || filters.supplier_id !== null;
    const severalShops = shops.length > 1;
    const columns = 5 + (severalShops ? 1 : 0) + (canSeeCosts ? 1 : 0);

    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref({ ...filters, ...changes }),
            {},
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('backoffice.receipts.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.receipts.title')}
                    description={t('backoffice.receipts.description')}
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
                                        'backoffice.receipts.supplier',
                                    )}
                                    data-test="filter-supplier"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('backoffice.receipts.all_suppliers')}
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
                        {canReceive && (
                            <Button
                                asChild
                                className="sm:ml-auto"
                                data-test="receive-stock"
                            >
                                <Link href={receipts.create()}>
                                    <PackagePlus />
                                    {t('backoffice.receipts.receive')}
                                </Link>
                            </Button>
                        )}
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.receipts.columns.number')}
                            </Th>
                            <Th>{t('backoffice.receipts.columns.when')}</Th>
                            <Th>{t('backoffice.receipts.columns.supplier')}</Th>
                            {severalShops && (
                                <Th>{t('backoffice.receipts.columns.shop')}</Th>
                            )}
                            <Th className="text-right">
                                {t('backoffice.receipts.columns.items')}
                            </Th>
                            <Th last={!canSeeCosts}>
                                {t('backoffice.receipts.columns.who')}
                            </Th>
                            {canSeeCosts && (
                                <Th last className="text-right">
                                    {t('backoffice.receipts.columns.total')}
                                </Th>
                            )}
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={columns}>
                                    {filtered ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.receipts.none_found',
                                            )}
                                            description={t(
                                                'backoffice.stock.none_found_hint',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link
                                                        href={receipts.index()}
                                                    >
                                                        {t(
                                                            'backoffice.receipts.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={Truck}
                                            title={t(
                                                'backoffice.receipts.none',
                                            )}
                                            description={t(
                                                'backoffice.receipts.none_hint',
                                            )}
                                            action={
                                                canReceive ? (
                                                    <Button asChild>
                                                        <Link
                                                            href={receipts.create()}
                                                        >
                                                            <PackagePlus />
                                                            {t(
                                                                'backoffice.receipts.receive',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                ) : undefined
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {list.map((receipt) => (
                                <TableRow
                                    key={receipt.id}
                                    data-test="receipt-row"
                                >
                                    <Td first className="whitespace-nowrap">
                                        <Link
                                            href={receipts.show(receipt.id)}
                                            className="font-mono font-medium text-foreground hover:text-primary"
                                        >
                                            {receipt.number}
                                        </Link>
                                        {receipt.reverses && (
                                            <div>
                                                <Badge variant="warning">
                                                    {t(
                                                        'backoffice.receipts.reverses',
                                                        {
                                                            number: receipt.reverses,
                                                        },
                                                    )}
                                                </Badge>
                                            </div>
                                        )}
                                    </Td>
                                    <Td className="whitespace-nowrap text-muted-foreground">
                                        <time dateTime={receipt.at}>
                                            {formatMoment(receipt.at)}
                                        </time>
                                    </Td>
                                    <Td>
                                        {receipt.supplier ?? (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'backoffice.receipts.no_supplier',
                                                )}
                                            </span>
                                        )}
                                        {receipt.supplier_invoice && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.receipts.invoice',
                                                    {
                                                        invoice:
                                                            receipt.supplier_invoice,
                                                    },
                                                )}
                                            </div>
                                        )}
                                    </Td>
                                    {severalShops && <Td>{receipt.shop}</Td>}
                                    <Td className="text-right tabular-nums">
                                        {t('backoffice.receipts.items_count', {
                                            count: receipt.lines,
                                        })}
                                    </Td>
                                    <Td
                                        last={!canSeeCosts}
                                        className="whitespace-nowrap"
                                    >
                                        {receipt.by ?? '—'}
                                    </Td>
                                    {canSeeCosts && (
                                        <Td
                                            last
                                            className="text-right whitespace-nowrap tabular-nums"
                                        >
                                            {receipt.total === null
                                                ? '—'
                                                : `${receipt.currency} ${receipt.total}`}
                                        </Td>
                                    )}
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

GoodsReceived.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.receipts.title', href: receipts.index() },
    ],
};
