import { Head, Link, router } from '@inertiajs/react';
import { CalendarClock, Download } from 'lucide-react';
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
import { Checkbox } from '@/components/ui/checkbox';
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
import shifts from '@/routes/business/shifts';

export type ShiftStatus = 'open' | 'closed' | 'closed_by_office';

type Result = {
    currency: string;
    expected: string;
    counted: string;
    variance: string;
    over: boolean;
};

type Row = {
    id: string;
    shop: string;
    till: string;
    opened_by: string;
    opened_at: string;
    closed_at: string | null;
    status: ShiftStatus;
    results: Result[];
    over: boolean;
    open_days: number | null;
};

type Filters = {
    store: string | null;
    device: string | null;
    cashier: string | null;
    from: string | null;
    to: string | null;
    status: string | null;
    over: string | null;
};

type Option = { id: string; name: string };

const ALL = 'all';

export function StatusBadge({ status }: { status: ShiftStatus }) {
    const { t } = useTrans();

    return (
        <Badge variant={status === 'open' ? 'default' : 'secondary'}>
            {t(`backoffice.shifts.statuses.${status}`)}
        </Badge>
    );
}

/** "+1.00" for a surplus, "-1.00" short, "0.00" exact. */
const signed = (amount: string): string =>
    amount.startsWith('-') || /^0(\.0+)?$/.test(amount) ? amount : `+${amount}`;

/**
 * SHF-07, ADR 0034, ADR 0024: every till shift, newest first, with its
 * till, who opened it, when it opened and closed, and per currency the
 * difference between the cash expected and counted; filters by shop, till,
 * person, days, open or closed and over the threshold; CSV.
 */
export default function Shifts({
    shifts: list,
    filters,
    options,
}: {
    shifts: { data: Row[]; pagination: Pagination };
    filters: Filters;
    options: { stores: Option[]; devices: Option[]; cashiers: Option[] };
    can_close: boolean;
}) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = Object.values(filters).some((value) => value !== null);
    const query = Object.fromEntries(
        Object.entries(filters).filter(([, value]) => value !== null),
    ) as Record<string, string>;

    // A filter change starts again from page 1, keeping the page size.
    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref(changes),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const pick = (
        id: string,
        label: string,
        any: string,
        value: string | null,
        items: Option[],
        key: keyof Filters,
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select
                value={value ?? ALL}
                onValueChange={(next) =>
                    go({ [key]: next === ALL ? null : next })
                }
            >
                <SelectTrigger id={id} className="w-full" data-test={id}>
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={ALL}>{any}</SelectItem>
                    {items.map((item) => (
                        <SelectItem key={item.id} value={item.id}>
                            {item.name}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );

    return (
        <>
            <Head title={t('backoffice.shifts.title')} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <Heading
                        title={t('backoffice.shifts.title')}
                        description={t('backoffice.shifts.description')}
                    />
                    <Button variant="outline" asChild>
                        <a
                            href={shifts.export.url({ query })}
                            data-test="shifts-export"
                        >
                            <Download />
                            {t('backoffice.shifts.export')}
                        </a>
                    </Button>
                </div>

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.shifts.filters.title')}
                        </h2>
                        <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {options.stores.length > 1 &&
                                pick(
                                    'shifts-shop',
                                    t('backoffice.shifts.filters.shop'),
                                    t('backoffice.shifts.filters.all_shops'),
                                    filters.store,
                                    options.stores,
                                    'store',
                                )}
                            {pick(
                                'shifts-till',
                                t('backoffice.shifts.filters.till'),
                                t('backoffice.shifts.filters.all_tills'),
                                filters.device,
                                options.devices,
                                'device',
                            )}
                            {pick(
                                'shifts-person',
                                t('backoffice.shifts.filters.person'),
                                t('backoffice.shifts.filters.everyone'),
                                filters.cashier,
                                options.cashiers,
                                'cashier',
                            )}
                            {pick(
                                'shifts-status',
                                t('backoffice.shifts.filters.status'),
                                t('backoffice.shifts.filters.any_status'),
                                filters.status,
                                (['open', 'closed'] as const).map((s) => ({
                                    id: s,
                                    name: t(`backoffice.shifts.statuses.${s}`),
                                })),
                                'status',
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="shifts-from">
                                    {t('backoffice.shifts.filters.from')}
                                </Label>
                                <DatePicker
                                    id="shifts-from"
                                    value={filters.from}
                                    max={filters.to}
                                    onChange={(day) => go({ from: day })}
                                    test="filter-from"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="shifts-to">
                                    {t('backoffice.shifts.filters.to')}
                                </Label>
                                <DatePicker
                                    id="shifts-to"
                                    value={filters.to}
                                    min={filters.from}
                                    onChange={(day) => go({ to: day })}
                                    test="filter-to"
                                />
                            </div>
                            <div className="flex h-9 items-center gap-2">
                                <Checkbox
                                    id="shifts-over"
                                    checked={filters.over === '1'}
                                    onCheckedChange={(checked) =>
                                        go({
                                            over: checked === true ? '1' : null,
                                        })
                                    }
                                />
                                <Label htmlFor="shifts-over">
                                    {t('backoffice.shifts.filters.over')}
                                </Label>
                            </div>
                            {filtered && (
                                <Button
                                    variant="ghost"
                                    onClick={() =>
                                        go({
                                            store: null,
                                            device: null,
                                            cashier: null,
                                            from: null,
                                            to: null,
                                            status: null,
                                            over: null,
                                        })
                                    }
                                >
                                    {t('backoffice.shifts.filters.clear')}
                                </Button>
                            )}
                        </div>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.shifts.columns.shift')}
                            </Th>
                            <Th>{t('backoffice.shifts.columns.opened_by')}</Th>
                            <Th>{t('backoffice.shifts.columns.closed')}</Th>
                            <Th>{t('backoffice.shifts.columns.status')}</Th>
                            <Th last className="text-right">
                                {t('backoffice.shifts.columns.difference')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.data.length === 0 && (
                                <EmptyRow columns={5}>
                                    <EmptyState
                                        icon={CalendarClock}
                                        tone="bg-secondary text-secondary-foreground"
                                        title={t(
                                            filtered
                                                ? 'backoffice.shifts.none_found'
                                                : 'backoffice.shifts.none',
                                        )}
                                        description={t(
                                            'backoffice.shifts.hint',
                                        )}
                                    />
                                </EmptyRow>
                            )}
                            {list.data.map((row) => (
                                <TableRow key={row.id} data-test="shift-row">
                                    <Td first>
                                        <Link
                                            href={shifts.show(row.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {row.till}
                                        </Link>
                                        <div className="text-[0.8125rem] whitespace-nowrap text-muted-foreground">
                                            {options.stores.length > 1 &&
                                                `${row.shop} · `}
                                            {row.opened_at}
                                        </div>
                                    </Td>
                                    <Td>{row.opened_by}</Td>
                                    <Td className="whitespace-nowrap">
                                        {row.closed_at ?? '—'}
                                    </Td>
                                    <Td>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <StatusBadge status={row.status} />
                                            {row.open_days !== null &&
                                                row.open_days > 0 && (
                                                    <span className="text-[0.8125rem] text-warning">
                                                        {t(
                                                            'backoffice.shifts.open_days',
                                                            {
                                                                count: row.open_days,
                                                            },
                                                        )}
                                                    </span>
                                                )}
                                        </div>
                                    </Td>
                                    <Td last className="text-right">
                                        {row.results.length === 0
                                            ? '—'
                                            : row.results.map((result) => (
                                                  <div
                                                      key={result.currency}
                                                      className={`whitespace-nowrap tabular-nums ${result.over ? 'font-medium text-destructive' : ''}`}
                                                  >
                                                      {result.currency}{' '}
                                                      {signed(result.variance)}
                                                  </div>
                                              ))}
                                        {row.over && (
                                            <Badge
                                                variant="destructive"
                                                className="mt-1"
                                            >
                                                {t('backoffice.shifts.over')}
                                            </Badge>
                                        )}
                                    </Td>
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>
                    <TableFooter pagination={list.pagination} href={pageHref} />
                </Card>
            </div>
        </>
    );
}

Shifts.layout = {
    breadcrumbs: [{ title: 'backoffice.shifts.title', href: shifts.index() }],
};
