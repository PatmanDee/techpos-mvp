import { Head, Link, router } from '@inertiajs/react';
import { Banknote, ImageIcon, Plus } from 'lucide-react';
import { useState } from 'react';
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
import type { ExpenseCategoryOption } from '@/components/expense-category-select';
import { ReverseExpenseDialog } from '@/components/expense-dialogs';
import { ExpensePayOuts } from '@/components/expense-pay-outs';
import type { PayOuts } from '@/components/expense-pay-outs';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import { Badge } from '@/components/ui/badge';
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
import expenses from '@/routes/business/expenses';

type Row = {
    id: string;
    day: string;
    category: string;
    shop: string | null;
    currency: string;
    amount: string;
    rate: string;
    method: string;
    note: string | null;
    by: string | null;
    till: string | null;
    has_photo: boolean;
    reversed: boolean;
    reversed_note: string | null;
};

type Filters = {
    store: string | null;
    category: string | null;
    from: string | null;
    to: string | null;
};

type Props = {
    expenses: { data: Row[]; pagination: Pagination };
    total: { currency: string; amount: string };
    pay_outs: PayOuts | null;
    filters: Filters;
    options: {
        stores: { id: string; name: string }[];
        categories: ExpenseCategoryOption[];
    };
    can_manage: boolean;
};

const ALL = 'all';

/** The expenses of no one shop, as the server names them. */
const WHOLE_BUSINESS = 'business';

/**
 * EXP-01, ADR 0035, ADR 0024: what the business spent, newest first, from
 * the tills and the office, with the total at the stored rates. An expense
 * is never edited: it is reversed and added again.
 */
export default function Expenses({
    expenses: list,
    total,
    pay_outs: payOuts,
    filters,
    options,
    can_manage: canManage,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const [reversing, setReversing] = useState<Row | null>(null);
    const filtered = Object.values(filters).some((value) => value !== null);

    // A filter change starts again from page 1, keeping the page size.
    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref(changes),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const addButton = canManage ? (
        <Button asChild>
            <Link href={expenses.create()} data-test="add-expense">
                <Plus />
                {t('backoffice.expenses.add')}
            </Link>
        </Button>
    ) : null;

    const pick = (
        key: 'store' | 'category',
        label: string,
        any: string,
        items: ExpenseCategoryOption[],
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={`expenses-${key}`}>{label}</Label>
            <Select
                value={filters[key] ?? ALL}
                onValueChange={(next) =>
                    go({ [key]: next === ALL ? null : next })
                }
            >
                <SelectTrigger
                    id={`expenses-${key}`}
                    className="w-full"
                    data-test={`filter-${key}`}
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={ALL}>{any}</SelectItem>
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
            <Head title={t('backoffice.expenses.title')} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-1">
                        <Heading
                            title={t('backoffice.expenses.title')}
                            description={t('backoffice.expenses.description')}
                        />
                        <Hint>{t('backoffice.expenses.hint')}</Hint>
                    </div>
                    {addButton}
                </div>

                {payOuts !== null && payOuts.count > 0 && (
                    <ExpensePayOuts
                        payOuts={payOuts}
                        categories={options.categories}
                    />
                )}

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.expenses.filters.title')}
                        </h2>
                        <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {pick(
                                'store',
                                t('backoffice.expenses.filters.shop'),
                                t('backoffice.expenses.filters.all_shops'),
                                [
                                    ...options.stores.map((store) => ({
                                        value: store.id,
                                        label: store.name,
                                    })),
                                    {
                                        value: WHOLE_BUSINESS,
                                        label: t(
                                            'backoffice.expenses.whole_business',
                                        ),
                                    },
                                ],
                            )}
                            {pick(
                                'category',
                                t('backoffice.expenses.filters.category'),
                                t('backoffice.expenses.filters.all_categories'),
                                options.categories,
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="expenses-from">
                                    {t('backoffice.expenses.filters.from')}
                                </Label>
                                <DatePicker
                                    id="expenses-from"
                                    value={filters.from}
                                    max={filters.to}
                                    onChange={(day) => go({ from: day })}
                                    test="filter-from"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="expenses-to">
                                    {t('backoffice.expenses.filters.to')}
                                </Label>
                                <DatePicker
                                    id="expenses-to"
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
                                            store: null,
                                            category: null,
                                            from: null,
                                            to: null,
                                        })
                                    }
                                >
                                    {t('backoffice.expenses.filters.clear')}
                                </Button>
                            )}
                        </div>
                        <div>
                            <p className="flex flex-wrap items-baseline gap-x-2">
                                <span className="text-muted-foreground">
                                    {t('backoffice.expenses.total')}
                                </span>
                                <span
                                    className="text-xl font-medium tabular-nums"
                                    data-test="expenses-total"
                                >
                                    {total.currency} {total.amount}
                                </span>
                            </p>
                            <Hint>{t('backoffice.expenses.total_hint')}</Hint>
                        </div>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.expenses.columns.expense')}
                            </Th>
                            <Th>{t('backoffice.expenses.columns.paid')}</Th>
                            <Th>{t('backoffice.expenses.columns.by')}</Th>
                            <Th last={!canManage} className="text-right">
                                {t('backoffice.expenses.columns.amount')}
                            </Th>
                            {canManage && (
                                <Th last className="text-right">
                                    {t('backoffice.expenses.columns.actions')}
                                </Th>
                            )}
                        </TableHead>
                        <TableBody>
                            {list.data.length === 0 && (
                                <EmptyRow columns={canManage ? 5 : 4}>
                                    <EmptyState
                                        icon={Banknote}
                                        title={t(
                                            filtered
                                                ? 'backoffice.expenses.none_found'
                                                : 'backoffice.expenses.none',
                                        )}
                                        description={t(
                                            'backoffice.expenses.description',
                                        )}
                                        action={filtered ? null : addButton}
                                    />
                                </EmptyRow>
                            )}
                            {list.data.map((row) => (
                                <TableRow key={row.id} data-test="expense-row">
                                    <Td first>
                                        <div className="flex flex-wrap items-center gap-2 font-medium">
                                            {row.category}
                                            {row.reversed && (
                                                <Badge variant="secondary">
                                                    {t(
                                                        'backoffice.expenses.reversed',
                                                    )}
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {row.day} ·{' '}
                                            {row.shop ??
                                                t(
                                                    'backoffice.expenses.whole_business',
                                                )}
                                        </div>
                                        {row.note !== null && (
                                            <div className="text-[0.8125rem] break-words">
                                                {row.note}
                                            </div>
                                        )}
                                        {row.reversed_note !== null && (
                                            <div className="text-[0.8125rem] break-words text-muted-foreground">
                                                {t(
                                                    'backoffice.expenses.reversed',
                                                )}
                                                : {row.reversed_note}
                                            </div>
                                        )}
                                    </Td>
                                    <Td>
                                        {row.method}
                                        {row.till !== null && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.expenses.from_till',
                                                    { till: row.till },
                                                )}
                                            </div>
                                        )}
                                        {row.has_photo && (
                                            <a
                                                href={expenses.photo.url(
                                                    row.id,
                                                )}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="flex items-center gap-1 text-[0.8125rem] whitespace-nowrap text-primary hover:underline"
                                            >
                                                <ImageIcon
                                                    aria-hidden="true"
                                                    className="size-3.5"
                                                />
                                                {t('backoffice.expenses.photo')}
                                            </a>
                                        )}
                                    </Td>
                                    <Td>{row.by ?? '—'}</Td>
                                    <Td
                                        last={!canManage}
                                        className="text-right"
                                    >
                                        <div
                                            className={`whitespace-nowrap tabular-nums ${row.reversed ? 'text-muted-foreground line-through' : ''}`}
                                        >
                                            {row.currency} {row.amount}
                                        </div>
                                        {row.currency !== total.currency && (
                                            <div className="text-[0.8125rem] whitespace-nowrap text-muted-foreground">
                                                {t('backoffice.expenses.rate', {
                                                    rate: row.rate,
                                                    base: total.currency,
                                                })}
                                            </div>
                                        )}
                                    </Td>
                                    {canManage && (
                                        <Td last className="text-right">
                                            {!row.reversed && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setReversing(row)
                                                    }
                                                    data-test="reverse-expense"
                                                >
                                                    {t(
                                                        'backoffice.expenses.reverse.button',
                                                    )}
                                                </Button>
                                            )}
                                        </Td>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>
                    <TableFooter pagination={list.pagination} href={pageHref} />
                </Card>
            </div>

            {reversing !== null && (
                <ReverseExpenseDialog
                    key={reversing.id}
                    expense={{
                        id: reversing.id,
                        amount: `${reversing.currency} ${reversing.amount}`,
                        category: reversing.category,
                    }}
                    onClose={() => setReversing(null)}
                />
            )}
        </>
    );
}

Expenses.layout = {
    breadcrumbs: [
        { title: 'backoffice.expenses.title', href: expenses.index() },
    ],
};
