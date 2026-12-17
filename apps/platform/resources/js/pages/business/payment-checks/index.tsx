import { Head, Link, router } from '@inertiajs/react';
import { Download, ShieldCheck, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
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
import { Hint } from '@/components/hint';
import { PaymentActions, PaymentBadges } from '@/components/payment-decisions';
import type { Payment } from '@/components/payment-decisions';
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
import checks from '@/routes/business/payment-checks';

type Option = { value: string; label: string };

type Filters = {
    status: string | null;
    store: string | null;
    cashier: string | null;
    method: string | null;
    from: string | null;
    to: string | null;
};

type Props = {
    payments: { data: Payment[]; pagination: Pagination };
    totals: {
        method: string;
        currency: string;
        taken: string;
        accepted: string;
        not_received: string;
        unverified: string;
        unverified_count: number;
    }[];
    cashiers: {
        name: string | null;
        currency: string;
        amount: string;
        count: number;
    }[];
    reused: number;
    not_synced: string[];
    filters: Filters;
    options: {
        statuses: Option[];
        stores: Option[];
        cashiers: Option[];
        methods: Option[];
    };
};

const ALL = 'all';

const AMOUNTS = ['taken', 'accepted', 'not_received', 'unverified'] as const;

function Warning({ children, test }: { children: ReactNode; test: string }) {
    return (
        <div
            role="alert"
            className="flex items-start gap-3 rounded-md border border-warning/40 bg-warning/10 px-4 py-3 text-[0.9375rem]"
            data-test={test}
        >
            <TriangleAlert
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-warning"
            />
            <div className="min-w-0">{children}</div>
        </div>
    );
}

/**
 * PAY-10, PAY-11, LPV-06, ADR 0036, ADR 0024: the electronic payments the
 * tills recorded, so a person can confirm the money came. Deciding never
 * changes a sale.
 */
export default function PaymentChecks({
    payments,
    totals,
    cashiers,
    reused,
    not_synced: notSynced,
    filters,
    options,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = Object.values(filters).some((value) => value !== null);

    // A filter change starts again from page 1, keeping the page size.
    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref(changes),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const query = Object.fromEntries(
        Object.entries(filters).filter(([, value]) => value !== null),
    ) as Record<string, string>;

    const pick = (
        key: 'status' | 'store' | 'cashier' | 'method',
        any: string,
        items: Option[],
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={`payments-${key}`}>
                {t(`backoffice.payment_checks.filters.${key}`)}
            </Label>
            <Select
                value={filters[key] ?? ALL}
                onValueChange={(next) =>
                    go({ [key]: next === ALL ? null : next })
                }
            >
                <SelectTrigger
                    id={`payments-${key}`}
                    className="w-full"
                    data-test={`filter-${key}`}
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={ALL}>
                        {t(`backoffice.payment_checks.filters.${any}`)}
                    </SelectItem>
                    {items.map((item) => (
                        <SelectItem key={item.value} value={item.value}>
                            {item.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );

    return (
        <>
            <Head title={t('backoffice.payment_checks.title')} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-1">
                        <Heading
                            title={t('backoffice.payment_checks.title')}
                            description={t(
                                'backoffice.payment_checks.description',
                            )}
                        />
                        <Hint>{t('backoffice.payment_checks.hint')}</Hint>
                    </div>
                    <Button variant="outline" asChild>
                        <a
                            href={checks.export.url({ query })}
                            data-test="payments-export"
                        >
                            <Download />
                            {t('backoffice.payment_checks.export')}
                        </a>
                    </Button>
                </div>

                {reused > 0 && filters.status !== 'reused' && (
                    <Warning test="payments-reused">
                        {t('backoffice.payment_checks.reused_alert', {
                            count: reused,
                        })}{' '}
                        <Link
                            href={checks.index({ query: { status: 'reused' } })}
                            className="font-medium text-primary hover:underline"
                        >
                            {t('backoffice.payment_checks.reused_show')}
                        </Link>
                    </Warning>
                )}
                {notSynced.length > 0 && (
                    <Warning test="payments-not-synced">
                        {t('backoffice.payment_checks.not_synced', {
                            shops: notSynced.join(', '),
                        })}
                    </Warning>
                )}

                <div className="grid items-start gap-6 xl:grid-cols-3">
                    <Card className="gap-0 py-0 xl:col-span-2">
                        <div className="space-y-1 p-6">
                            <h2 className="text-lg font-medium">
                                {t('backoffice.payment_checks.totals.title')}
                            </h2>
                            <Hint>
                                {t('backoffice.payment_checks.totals.hint')}
                            </Hint>
                        </div>
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    {t(
                                        'backoffice.payment_checks.totals.method',
                                    )}
                                </Th>
                                {AMOUNTS.map((key, i) => (
                                    <Th
                                        key={key}
                                        last={i === AMOUNTS.length - 1}
                                        className="text-right"
                                    >
                                        {t(
                                            `backoffice.payment_checks.totals.${key}`,
                                        )}
                                    </Th>
                                ))}
                            </TableHead>
                            <TableBody>
                                {totals.length === 0 && (
                                    <EmptyRow columns={5}>
                                        {t('backoffice.payment_checks.none')}
                                    </EmptyRow>
                                )}
                                {totals.map((total) => (
                                    <TableRow
                                        key={`${total.method}-${total.currency}`}
                                        data-test="payment-total"
                                    >
                                        <Td first className="font-medium">
                                            {total.method} {total.currency}
                                        </Td>
                                        {AMOUNTS.map((key, i) => (
                                            <Td
                                                key={key}
                                                last={i === AMOUNTS.length - 1}
                                                className="text-right whitespace-nowrap tabular-nums"
                                            >
                                                {total[key]}
                                            </Td>
                                        ))}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </DataTable>
                    </Card>

                    <Card className="gap-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.payment_checks.cashiers.title')}
                        </h2>
                        {cashiers.length === 0 ? (
                            <p className="text-muted-foreground">
                                {t('backoffice.payment_checks.cashiers.none')}
                            </p>
                        ) : (
                            <dl className="divide-y">
                                {cashiers.map((row) => (
                                    <div
                                        key={`${row.name}-${row.currency}`}
                                        className="flex justify-between gap-4 py-2"
                                        data-test="payment-cashier"
                                    >
                                        <dt className="min-w-0 break-words">
                                            {row.name ??
                                                t(
                                                    'backoffice.payment_checks.cashiers.nobody',
                                                )}
                                            <span className="block text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.payment_checks.cashiers.count',
                                                    { count: row.count },
                                                )}
                                            </span>
                                        </dt>
                                        <dd className="whitespace-nowrap tabular-nums">
                                            {row.currency} {row.amount}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                    </Card>
                </div>

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.payment_checks.filters.title')}
                        </h2>
                        <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {pick('status', 'all_statuses', options.statuses)}
                            {pick('method', 'all_methods', options.methods)}
                            {pick('cashier', 'all_cashiers', options.cashiers)}
                            {pick('store', 'all_stores', options.stores)}
                            <div className="grid gap-2">
                                <Label htmlFor="payments-from">
                                    {t(
                                        'backoffice.payment_checks.filters.from',
                                    )}
                                </Label>
                                <DatePicker
                                    id="payments-from"
                                    value={filters.from}
                                    max={filters.to}
                                    onChange={(day) => go({ from: day })}
                                    test="filter-from"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payments-to">
                                    {t('backoffice.payment_checks.filters.to')}
                                </Label>
                                <DatePicker
                                    id="payments-to"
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
                                            status: null,
                                            store: null,
                                            cashier: null,
                                            method: null,
                                            from: null,
                                            to: null,
                                        })
                                    }
                                >
                                    {t(
                                        'backoffice.payment_checks.filters.clear',
                                    )}
                                </Button>
                            )}
                        </div>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.payment_checks.columns.payment')}
                            </Th>
                            <Th>
                                {t('backoffice.payment_checks.columns.taken')}
                            </Th>
                            <Th>
                                {t('backoffice.payment_checks.columns.result')}
                            </Th>
                            <Th className="text-right">
                                {t('backoffice.payment_checks.columns.amount')}
                            </Th>
                            <Th last className="text-right">
                                {t('backoffice.payment_checks.columns.actions')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {payments.data.length === 0 && (
                                <EmptyRow columns={5}>
                                    <EmptyState
                                        icon={ShieldCheck}
                                        title={t(
                                            filtered
                                                ? 'backoffice.payment_checks.none_found'
                                                : 'backoffice.payment_checks.none',
                                        )}
                                        description={t(
                                            'backoffice.payment_checks.description',
                                        )}
                                        action={null}
                                    />
                                </EmptyRow>
                            )}
                            {payments.data.map((row) => (
                                <TableRow key={row.id} data-test="payment-row">
                                    <Td first>
                                        <Link
                                            href={checks.show(row.id)}
                                            className="font-medium break-all text-primary hover:underline"
                                        >
                                            {row.reference ??
                                                t(
                                                    'backoffice.payment_checks.no_reference',
                                                )}
                                        </Link>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {row.method} ·{' '}
                                            {row.receipt ??
                                                t(
                                                    'backoffice.payment_checks.on_account',
                                                )}
                                        </div>
                                    </Td>
                                    <Td>
                                        <span className="whitespace-nowrap">
                                            {row.at}
                                        </span>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {[row.by, row.shop]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </Td>
                                    <Td>
                                        <PaymentBadges payment={row} />
                                        {row.reason !== null && (
                                            <div className="mt-1 text-[0.8125rem] break-words text-muted-foreground">
                                                {t(
                                                    'backoffice.payment_checks.decided',
                                                    {
                                                        by:
                                                            row.decided_by ??
                                                            t(
                                                                'backoffice.payment_checks.someone',
                                                            ),
                                                        reason: row.reason,
                                                    },
                                                )}
                                            </div>
                                        )}
                                    </Td>
                                    <Td className="text-right whitespace-nowrap tabular-nums">
                                        {row.currency} {row.amount}
                                    </Td>
                                    <Td last className="text-right">
                                        <div className="flex flex-wrap justify-end gap-2">
                                            <PaymentActions payment={row} />
                                        </div>
                                    </Td>
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>
                    <TableFooter
                        pagination={payments.pagination}
                        href={pageHref}
                    />
                </Card>
            </div>
        </>
    );
}

PaymentChecks.layout = {
    breadcrumbs: [
        { title: 'backoffice.payment_checks.title', href: checks.index() },
    ],
};
