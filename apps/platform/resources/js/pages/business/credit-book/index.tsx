import { Head, Link, router } from '@inertiajs/react';
import { BookOpen, Download, Upload } from 'lucide-react';
import {
    DataTable,
    EmptyRow,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { DatePicker } from '@/components/ui/date-picker';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import creditBook from '@/routes/business/credit-book';
import { index as importPage } from '@/routes/business/credit-book/import';
import customers from '@/routes/business/customers';

type Amount = { currency: string; minor: number; amount: string };

const AGES = ['days_0_30', 'days_31_60', 'days_61_90', 'days_90_plus'] as const;

type Ages = Record<(typeof AGES)[number] | 'overdue', Amount>;

type Total = Ages & {
    currency: string;
    owed: Amount;
    in_credit: Amount;
    customers: number;
};

type Row = Ages & {
    id: string;
    name: string;
    balance: Amount;
    unapplied: Amount;
    over_limit: boolean;
};

type Props = {
    as_at: string;
    totals: Total[];
    customers: { data: Row[]; pagination: Pagination };
    can_open: boolean;
    can_import: boolean;
};

const money = (value: Amount): string => `${value.currency} ${value.amount}`;
const plain = (value: Amount): string =>
    value.minor === 0 ? '—' : value.amount;

/**
 * CRD-06, ADR 0033 part 7: what customers owe on account as at the end of
 * any day, per account currency and never converted, by age (0–30, 31–60,
 * 61–90 and over 90 days) with what is overdue; customers over their limit
 * or paid ahead marked; and the list as CSV.
 */
export default function CreditBook({
    as_at,
    totals,
    customers: list,
    can_open,
    can_import,
}: Props) {
    const { t } = useTrans();
    const pageHref = usePageHref();
    const columns = AGES.length + 3;

    return (
        <>
            <Head title={t('backoffice.credit_book.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.credit_book.title')}
                    description={t('backoffice.credit_book.description')}
                />

                <div className="flex flex-wrap items-end gap-3">
                    <div className="grid gap-2">
                        <Label htmlFor="credit-book-as-at">
                            {t('backoffice.credit_book.as_at')}
                        </Label>
                        <DatePicker
                            id="credit-book-as-at"
                            value={as_at}
                            clearable={false}
                            onChange={(day) =>
                                day !== null &&
                                router.get(
                                    creditBook.index({
                                        query: { as_at: day },
                                    }),
                                    {},
                                    { preserveState: true, replace: true },
                                )
                            }
                            className="w-48"
                            test="credit-book-as-at"
                        />
                    </div>
                    {can_import && (
                        <Button
                            variant="outline"
                            asChild
                            className="sm:ml-auto"
                        >
                            <Link
                                href={importPage()}
                                data-test="credit-book-import"
                            >
                                <Upload />
                                {t('backoffice.credit.import.open')}
                            </Link>
                        </Button>
                    )}
                    <Button
                        variant="outline"
                        asChild
                        className={can_import ? '' : 'sm:ml-auto'}
                    >
                        <a
                            href={creditBook.export.url({ query: { as_at } })}
                            data-test="credit-book-export"
                        >
                            <Download />
                            {t('backoffice.credit_book.export')}
                        </a>
                    </Button>
                </div>

                {totals.length > 0 && (
                    <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                        {totals.map((total) => (
                            <Card
                                key={total.currency}
                                data-test="credit-book-total"
                            >
                                <CardHeader>
                                    <CardTitle>{total.currency}</CardTitle>
                                </CardHeader>
                                <CardContent className="grid gap-3">
                                    <div>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {t('backoffice.credit_book.owed')}
                                        </div>
                                        <div className="text-2xl font-medium tabular-nums">
                                            {money(total.owed)}
                                        </div>
                                    </div>
                                    <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-[0.875rem]">
                                        {AGES.map((age) => (
                                            <div
                                                key={age}
                                                className="flex justify-between gap-2"
                                            >
                                                <dt className="text-muted-foreground">
                                                    {t(
                                                        `backoffice.credit_book.columns.${age}`,
                                                    )}
                                                </dt>
                                                <dd className="tabular-nums">
                                                    {plain(total[age])}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                    {total.overdue.minor !== 0 && (
                                        <div>
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.credit_book.overdue',
                                                )}
                                            </div>
                                            <div className="font-medium text-destructive tabular-nums">
                                                {money(total.overdue)}
                                            </div>
                                        </div>
                                    )}
                                    {total.in_credit.minor !== 0 && (
                                        <div className="text-[0.875rem]">
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'backoffice.credit_book.in_credit',
                                                )}
                                                :
                                            </span>{' '}
                                            <span className="tabular-nums">
                                                {money(total.in_credit)}
                                            </span>
                                        </div>
                                    )}
                                    <div className="text-[0.875rem] text-muted-foreground">
                                        {t(
                                            'backoffice.credit_book.customers_count',
                                            { count: total.customers },
                                        )}
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}

                <Card className="gap-0 py-0">
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.credit_book.columns.customer')}
                            </Th>
                            <Th className="text-right">
                                {t('backoffice.credit_book.columns.balance')}
                            </Th>
                            {AGES.map((age) => (
                                <Th
                                    key={age}
                                    className="text-right whitespace-nowrap"
                                >
                                    {t(`backoffice.credit_book.columns.${age}`)}
                                </Th>
                            ))}
                            <Th last className="text-right">
                                {t('backoffice.credit_book.columns.overdue')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.data.length === 0 && (
                                <EmptyRow columns={columns}>
                                    <EmptyState
                                        icon={BookOpen}
                                        tone="bg-secondary text-secondary-foreground"
                                        title={t(
                                            'backoffice.credit_book.empty',
                                        )}
                                        description={t(
                                            'backoffice.credit_book.empty_hint',
                                        )}
                                    />
                                </EmptyRow>
                            )}
                            {list.data.map((row) => (
                                <TableRow
                                    key={`${row.id}-${row.balance.currency}`}
                                    data-test="credit-book-row"
                                >
                                    <Td first>
                                        {row.name === '' ? (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'backoffice.credit_book.erased',
                                                )}
                                            </span>
                                        ) : can_open ? (
                                            <Link
                                                href={customers.show(row.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {row.name}
                                            </Link>
                                        ) : (
                                            row.name
                                        )}
                                        {row.over_limit && (
                                            <Badge
                                                variant="destructive"
                                                className="ml-2"
                                            >
                                                {t(
                                                    'backoffice.credit_book.over_limit',
                                                )}
                                            </Badge>
                                        )}
                                        {row.balance.minor < 0 && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-2"
                                            >
                                                {t(
                                                    'backoffice.credit_book.paid_ahead',
                                                )}
                                            </Badge>
                                        )}
                                    </Td>
                                    <Td className="text-right font-medium whitespace-nowrap tabular-nums">
                                        {money(row.balance)}
                                    </Td>
                                    {AGES.map((age) => (
                                        <Td
                                            key={age}
                                            className="text-right whitespace-nowrap tabular-nums"
                                        >
                                            {plain(row[age])}
                                        </Td>
                                    ))}
                                    <Td
                                        last
                                        className={`text-right whitespace-nowrap tabular-nums ${row.overdue.minor > 0 ? 'text-destructive' : ''}`}
                                    >
                                        {plain(row.overdue)}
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

CreditBook.layout = {
    breadcrumbs: [
        { title: 'backoffice.credit_book.title', href: creditBook.index() },
    ],
};
