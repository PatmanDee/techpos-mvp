import { Head, Link, router } from '@inertiajs/react';
import { Download, Wallet } from 'lucide-react';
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
import customers from '@/routes/business/customers';
import storeCredit from '@/routes/business/store-credit';

type Amount = { currency: string; minor: number; amount: string };

type Total = {
    currency: string;
    owed: Amount;
    overdrawn: Amount;
    customers: number;
};

type Row = { id: string; name: string; balances: Amount[] };

type Props = {
    as_at: string;
    totals: Total[];
    customers: { data: Row[]; pagination: Pagination };
    can_open: boolean;
};

const money = (value: Amount): string => `${value.currency} ${value.amount}`;

/**
 * WAL-05, ADR 0032 part 6: what the shop owes in store credit, per
 * currency and never converted, as at the end of any day; who holds it,
 * overdrawn balances marked; and the list as CSV.
 */
export default function StoreCredit({
    as_at,
    totals,
    customers: list,
    can_open,
}: Props) {
    const { t } = useTrans();
    const pageHref = usePageHref();

    return (
        <>
            <Head title={t('backoffice.store_credit.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.store_credit.title')}
                    description={t('backoffice.store_credit.description')}
                />

                <div className="flex flex-wrap items-end gap-3">
                    <div className="grid gap-2">
                        <Label htmlFor="store-credit-as-at">
                            {t('backoffice.store_credit.as_at')}
                        </Label>
                        <DatePicker
                            id="store-credit-as-at"
                            value={as_at}
                            clearable={false}
                            onChange={(day) =>
                                day !== null &&
                                router.get(
                                    storeCredit.index({
                                        query: { as_at: day },
                                    }),
                                    {},
                                    { preserveState: true, replace: true },
                                )
                            }
                            className="w-48"
                            test="store-credit-as-at"
                        />
                    </div>
                    <Button variant="outline" asChild className="sm:ml-auto">
                        <a
                            href={storeCredit.export.url({
                                query: { as_at },
                            })}
                            data-test="store-credit-export"
                        >
                            <Download />
                            {t('backoffice.store_credit.export')}
                        </a>
                    </Button>
                </div>

                {totals.length > 0 && (
                    <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                        {totals.map((total) => (
                            <Card
                                key={total.currency}
                                data-test="store-credit-total"
                            >
                                <CardHeader>
                                    <CardTitle>{total.currency}</CardTitle>
                                </CardHeader>
                                <CardContent className="grid gap-3">
                                    <div>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {t('backoffice.store_credit.owed')}
                                        </div>
                                        <div className="text-2xl font-medium tabular-nums">
                                            {money(total.owed)}
                                        </div>
                                    </div>
                                    {total.overdrawn.minor !== 0 && (
                                        <div>
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.store_credit.overdrawn',
                                                )}
                                            </div>
                                            <div className="font-medium text-destructive tabular-nums">
                                                {money(total.overdrawn)}
                                            </div>
                                        </div>
                                    )}
                                    <div className="text-[0.875rem] text-muted-foreground">
                                        {t(
                                            'backoffice.store_credit.customers_count',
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
                                {t('backoffice.store_credit.columns.customer')}
                            </Th>
                            <Th last className="text-right">
                                {t('backoffice.store_credit.columns.balance')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.data.length === 0 && (
                                <EmptyRow columns={2}>
                                    <EmptyState
                                        icon={Wallet}
                                        tone="bg-secondary text-secondary-foreground"
                                        title={t(
                                            'backoffice.store_credit.empty',
                                        )}
                                        description={t(
                                            'backoffice.store_credit.empty_hint',
                                        )}
                                    />
                                </EmptyRow>
                            )}
                            {list.data.map((row) => (
                                <TableRow
                                    key={row.id}
                                    data-test="store-credit-row"
                                >
                                    <Td first>
                                        {row.name === '' ? (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'backoffice.store_credit.erased',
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
                                    </Td>
                                    <Td
                                        last
                                        className="text-right whitespace-nowrap tabular-nums"
                                    >
                                        <ul className="space-y-0.5">
                                            {row.balances.map((balance) => (
                                                <li key={balance.currency}>
                                                    {money(balance)}
                                                    {balance.minor < 0 && (
                                                        <Badge
                                                            variant="destructive"
                                                            className="ml-2"
                                                        >
                                                            {t(
                                                                'backoffice.wallet.overdrawn',
                                                            )}
                                                        </Badge>
                                                    )}
                                                </li>
                                            ))}
                                        </ul>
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

StoreCredit.layout = {
    breadcrumbs: [
        { title: 'backoffice.store_credit.title', href: storeCredit.index() },
    ],
};
