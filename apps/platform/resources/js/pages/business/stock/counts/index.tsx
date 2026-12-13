import { Head, Link, router } from '@inertiajs/react';
import { ClipboardList, Plus, Search } from 'lucide-react';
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
import { STATUS_BADGE } from '@/components/stock/count-status';
import type { CountStatus } from '@/components/stock/count-status';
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
import counts from '@/routes/business/stock/counts';

type Count = {
    id: string;
    number: string;
    shop: string | null;
    kind: 'full' | 'partial' | 'cycle';
    status: CountStatus;
    blind: boolean;
    items: number;
    counted: number;
    at: string;
    by: string | null;
};

type Filters = { store_id: string | null; status: string | null };

type Props = {
    counts: Count[];
    pagination: Pagination;
    filters: Filters;
    shops: { id: string; name: string; code: string }[];
    statuses: CountStatus[];
    canCount: boolean;
};

const ALL = 'all';

/**
 * CNT-01, ADR 0029: every stock count, newest first, by shop and status,
 * with how many of its items have been counted.
 */
export default function StockCounts({
    counts: list,
    pagination,
    filters,
    shops,
    statuses,
    canCount,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = filters.store_id !== null || filters.status !== null;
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
            <Head title={t('backoffice.counts.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.counts.title')}
                    description={t('backoffice.counts.description')}
                    hint={t('backoffice.counts.hint')}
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
                        <Select
                            value={filters.status ?? ALL}
                            onValueChange={(value) =>
                                go({ status: value === ALL ? null : value })
                            }
                        >
                            <SelectTrigger
                                className="w-full sm:w-48"
                                aria-label={t(
                                    'backoffice.counts.columns.status',
                                )}
                                data-test="filter-status"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('backoffice.counts.all_statuses')}
                                </SelectItem>
                                {statuses.map((status) => (
                                    <SelectItem key={status} value={status}>
                                        {t(
                                            `backoffice.counts.statuses.${status}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {canCount && (
                            <Button
                                asChild
                                className="sm:ml-auto"
                                data-test="new-count"
                            >
                                <Link href={counts.create()}>
                                    <Plus />
                                    {t('backoffice.counts.new')}
                                </Link>
                            </Button>
                        )}
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.counts.columns.number')}
                            </Th>
                            {severalShops && (
                                <Th>{t('backoffice.counts.columns.shop')}</Th>
                            )}
                            <Th>{t('backoffice.counts.columns.kind')}</Th>
                            <Th>{t('backoffice.counts.columns.status')}</Th>
                            <Th className="text-right">
                                {t('backoffice.counts.columns.progress')}
                            </Th>
                            <Th>{t('backoffice.counts.columns.when')}</Th>
                            <Th last>{t('backoffice.counts.columns.who')}</Th>
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={columns}>
                                    {filtered ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.counts.none_found',
                                            )}
                                            description={t(
                                                'backoffice.stock.none_found_hint',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link href={counts.index()}>
                                                        {t(
                                                            'backoffice.counts.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={ClipboardList}
                                            title={t('backoffice.counts.none')}
                                            description={t(
                                                'backoffice.counts.none_hint',
                                            )}
                                            action={
                                                canCount ? (
                                                    <Button asChild>
                                                        <Link
                                                            href={counts.create()}
                                                        >
                                                            <Plus />
                                                            {t(
                                                                'backoffice.counts.new',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                ) : undefined
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {list.map((count) => (
                                <TableRow key={count.id} data-test="count-row">
                                    <Td first className="whitespace-nowrap">
                                        <Link
                                            href={counts.show(count.id)}
                                            className="font-mono font-medium text-foreground hover:text-primary"
                                        >
                                            {count.number}
                                        </Link>
                                    </Td>
                                    {severalShops && <Td>{count.shop}</Td>}
                                    <Td className="whitespace-nowrap">
                                        {t(
                                            `backoffice.counts.kinds.${count.kind}`,
                                        )}
                                        {count.blind && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-2"
                                            >
                                                {t('backoffice.counts.blind')}
                                            </Badge>
                                        )}
                                    </Td>
                                    <Td>
                                        <Badge
                                            variant={STATUS_BADGE[count.status]}
                                        >
                                            {t(
                                                `backoffice.counts.statuses.${count.status}`,
                                            )}
                                        </Badge>
                                    </Td>
                                    <Td className="text-right whitespace-nowrap tabular-nums">
                                        {count.status === 'draft'
                                            ? '—'
                                            : t('backoffice.counts.progress', {
                                                  counted: count.counted,
                                                  total: count.items,
                                              })}
                                    </Td>
                                    <Td className="whitespace-nowrap text-muted-foreground">
                                        <time dateTime={count.at}>
                                            {formatMoment(count.at)}
                                        </time>
                                    </Td>
                                    <Td last className="whitespace-nowrap">
                                        {count.by ?? '—'}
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

StockCounts.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.counts.title', href: counts.index() },
    ],
};
