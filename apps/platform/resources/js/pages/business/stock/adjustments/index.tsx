import { Head, Link, router } from '@inertiajs/react';
import { ClipboardList, Search, SlidersHorizontal } from 'lucide-react';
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
import { Badge } from '@/components/ui/badge';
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
import adjustmentRoutes from '@/routes/business/stock/adjustments';

type Adjustment = {
    id: string;
    at: string;
    shop: string | null;
    reason: string;
    note: string | null;
    lines: number;
    by: string | null;
    via: string | null;
    /** A till's adjustment the server flagged (ADR 0027 part 8). */
    flagged: boolean;
    /** Only for people who may see costs; null when no line has a cost. */
    value: string | null;
};

type Filters = { store_id: string | null; reason: string | null };

type Props = {
    adjustments: Adjustment[];
    pagination: Pagination;
    filters: Filters;
    shops: { id: string; name: string; code: string }[];
    reasons: { value: string; label: string }[];
    canAdjust: boolean;
    canSeeCosts: boolean;
    baseCurrency: string;
};

const ALL = 'all';

/**
 * INV-03, ADR 0027: every stock adjustment, newest first, by shop and
 * reason. Adjustments are kept for good and never edited.
 */
export default function StockAdjustments({
    adjustments,
    pagination,
    filters,
    shops,
    reasons,
    canAdjust,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = filters.store_id !== null || filters.reason !== null;
    const severalShops = shops.length > 1;
    const columns = 4 + (severalShops ? 1 : 0) + (canSeeCosts ? 1 : 0);

    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref({ ...filters, ...changes }),
            {},
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('backoffice.stock.adjustments_page.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.stock.adjustments_page.title')}
                    description={t(
                        'backoffice.stock.adjustments_page.description',
                    )}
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
                            value={filters.reason ?? ALL}
                            onValueChange={(value) =>
                                go({ reason: value === ALL ? null : value })
                            }
                        >
                            <SelectTrigger
                                className="w-full sm:w-56"
                                aria-label={t(
                                    'backoffice.stock.adjustments_page.reason',
                                )}
                                data-test="filter-reason"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t(
                                        'backoffice.stock.adjustments_page.all_reasons',
                                    )}
                                </SelectItem>
                                {reasons.map((reason) => (
                                    <SelectItem
                                        key={reason.value}
                                        value={reason.value}
                                    >
                                        {reason.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {canAdjust && (
                            <Button
                                asChild
                                className="sm:ml-auto"
                                data-test="adjust-stock"
                            >
                                <Link href={adjustmentRoutes.create()}>
                                    <SlidersHorizontal />
                                    {t('backoffice.stock.adjust')}
                                </Link>
                            </Button>
                        )}
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t(
                                    'backoffice.stock.adjustments_page.columns.when',
                                )}
                            </Th>
                            <Th>
                                {t(
                                    'backoffice.stock.adjustments_page.columns.reason',
                                )}
                            </Th>
                            {severalShops && (
                                <Th>
                                    {t(
                                        'backoffice.stock.adjustments_page.columns.shop',
                                    )}
                                </Th>
                            )}
                            <Th className="text-right">
                                {t(
                                    'backoffice.stock.adjustments_page.columns.items',
                                )}
                            </Th>
                            <Th last={!canSeeCosts}>
                                {t(
                                    'backoffice.stock.adjustments_page.columns.who',
                                )}
                            </Th>
                            {canSeeCosts && (
                                <Th last className="text-right">
                                    {t(
                                        'backoffice.stock.adjustments_page.columns.value',
                                        { currency: baseCurrency },
                                    )}
                                </Th>
                            )}
                        </TableHead>
                        <TableBody>
                            {adjustments.length === 0 && (
                                <EmptyRow columns={columns}>
                                    {filtered ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.stock.adjustments_page.none_found',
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
                                                        href={adjustmentRoutes.index()}
                                                    >
                                                        {t(
                                                            'backoffice.stock.adjustments_page.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={ClipboardList}
                                            title={t(
                                                'backoffice.stock.adjustments_page.none',
                                            )}
                                            description={t(
                                                'backoffice.stock.adjustments_page.none_hint',
                                            )}
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {adjustments.map((adjustment) => (
                                <TableRow
                                    key={adjustment.id}
                                    data-test="adjustment-row"
                                >
                                    <Td
                                        first
                                        className="whitespace-nowrap text-muted-foreground"
                                    >
                                        <time dateTime={adjustment.at}>
                                            {formatMoment(adjustment.at)}
                                        </time>
                                    </Td>
                                    <Td>
                                        <Link
                                            href={adjustmentRoutes.show(
                                                adjustment.id,
                                            )}
                                            className="font-medium text-foreground hover:text-primary"
                                        >
                                            {t(
                                                `backoffice.stock.reasons.${adjustment.reason}`,
                                            )}
                                        </Link>
                                        {adjustment.flagged && (
                                            <Badge
                                                variant="warning"
                                                className="ml-2"
                                                data-test="adjustment-flagged"
                                            >
                                                {t(
                                                    'backoffice.stock.adjustments_page.needs_attention',
                                                )}
                                            </Badge>
                                        )}
                                        {adjustment.note && (
                                            <div className="line-clamp-1 text-[0.8125rem] text-muted-foreground">
                                                {adjustment.note}
                                            </div>
                                        )}
                                    </Td>
                                    {severalShops && <Td>{adjustment.shop}</Td>}
                                    <Td className="text-right tabular-nums">
                                        {t(
                                            'backoffice.stock.adjustments_page.items_count',
                                            { count: adjustment.lines },
                                        )}
                                    </Td>
                                    <Td
                                        last={!canSeeCosts}
                                        className="whitespace-nowrap"
                                    >
                                        {adjustment.by ?? '—'}
                                        {adjustment.via && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.stock.adjustments_page.on_till',
                                                    { till: adjustment.via },
                                                )}
                                            </div>
                                        )}
                                    </Td>
                                    {canSeeCosts && (
                                        <Td
                                            last
                                            className="text-right tabular-nums"
                                        >
                                            {adjustment.value ?? '—'}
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

StockAdjustments.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        {
            title: 'backoffice.stock.adjustments_page.title',
            href: adjustmentRoutes.index(),
        },
    ],
};
