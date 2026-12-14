import { Head, Link, router } from '@inertiajs/react';
import {
    ArchiveRestore,
    Eye,
    MessageCircle,
    Plus,
    Search,
    SquarePen,
    UserRound,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import {
    DataTable,
    EmptyRow,
    InitialsTile,
    SortTh,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    useListHref,
    usePageHref,
} from '@/components/data-table';
import type { Pagination, Sort } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { RowActions } from '@/components/row-actions';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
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
import customers from '@/routes/business/customers';

type Amount = { currency: string; minor: number; amount: string };

type Customer = {
    id: string;
    name: string;
    phone: string | null;
    group: string | null;
    level: string | null;
    consents_messages: boolean;
    spend: Amount | null;
    last_at: string | null;
    archived: boolean;
};

type Filters = {
    status: 'active' | 'archived';
    q: string | null;
    group: string | null;
};

type Props = {
    customers: Customer[];
    pagination: Pagination;
    filters: Filters;
    sort: Sort;
    groups: { id: string; name: string; archived: boolean }[];
    counts: { active: number; archived: number };
};

const ALL = 'all';

/**
 * CUS-01, CUS-03, ADR 0024, ADR 0031: the people who buy. Active or
 * archived, by group, searched by name or phone, 25 to a page, with what
 * each has spent (in the base currency, at each sale's own rate) and when
 * they last bought. Open, edit and archive (or restore) are in each "⋮".
 */
export default function Customers({
    customers: list,
    pagination,
    filters,
    sort,
    groups,
    counts,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const [q, setQ] = useState(filters.q ?? '');
    const archived = filters.status === 'archived';
    const filtered = filters.q !== null || filters.group !== null;

    const search = (event: FormEvent): void => {
        event.preventDefault();
        router.get(
            listHref({ q: q.trim() }),
            {},
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title={t('backoffice.customers.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.customers.title')}
                    description={t('backoffice.customers.description')}
                />

                <Card className="gap-0 py-0">
                    <div className="flex flex-wrap items-center gap-3 px-6 py-4">
                        <div
                            className="inline-flex rounded-md border p-0.5"
                            role="tablist"
                        >
                            {(['active', 'archived'] as const).map((status) => (
                                <Link
                                    key={status}
                                    href={listHref({
                                        status:
                                            status === 'archived'
                                                ? 'archived'
                                                : null,
                                        q: filters.q,
                                        group: filters.group,
                                    })}
                                    role="tab"
                                    aria-selected={filters.status === status}
                                    className={cn(
                                        'rounded px-3 py-1.5 text-[0.875rem] font-medium transition-colors',
                                        filters.status === status
                                            ? 'bg-primary text-primary-foreground'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                    data-test={`customers-${status}`}
                                >
                                    {t(`backoffice.customers.${status}`)} (
                                    {counts[status]})
                                </Link>
                            ))}
                        </div>
                        <form onSubmit={search} className="w-full sm:w-72">
                            <Input
                                icon={Search}
                                type="search"
                                placeholder={t('backoffice.customers.search')}
                                aria-label={t('backoffice.customers.search')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </form>
                        {groups.length > 0 && (
                            <Select
                                value={filters.group ?? ALL}
                                onValueChange={(value) =>
                                    router.get(
                                        listHref({
                                            group: value === ALL ? null : value,
                                        }),
                                        {},
                                        { preserveState: true, replace: true },
                                    )
                                }
                            >
                                <SelectTrigger
                                    className="w-full sm:w-48"
                                    aria-label={t(
                                        'backoffice.customers.columns.group',
                                    )}
                                    data-test="customers-group"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('backoffice.customers.all_groups')}
                                    </SelectItem>
                                    {groups.map((group) => (
                                        <SelectItem
                                            key={group.id}
                                            value={group.id}
                                        >
                                            {group.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        <Button
                            asChild
                            className="sm:ml-auto"
                            data-test="add-customer"
                        >
                            <Link href={customers.create()}>
                                <Plus />
                                {t('backoffice.customers.add')}
                            </Link>
                        </Button>
                    </div>

                    <DataTable>
                        <TableHead>
                            <SortTh column="name" sort={sort} first>
                                {t('backoffice.customers.columns.name')}
                            </SortTh>
                            <Th>{t('backoffice.customers.columns.group')}</Th>
                            <Th className="text-right">
                                {t('backoffice.customers.columns.spend')}
                            </Th>
                            <Th>
                                {t('backoffice.customers.columns.last_visit')}
                            </Th>
                            <Th>
                                {t('backoffice.customers.columns.messages')}
                            </Th>
                            <Th last>
                                <span className="sr-only">
                                    {t('backoffice.table.actions')}
                                </span>
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={6}>
                                    {filtered ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.customers.none_found',
                                            )}
                                            description={t(
                                                'backoffice.customers.none_found_hint',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link
                                                        href={customers.index()}
                                                    >
                                                        {t(
                                                            'backoffice.customers.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : archived ? (
                                        <p className="py-6 text-muted-foreground">
                                            {t(
                                                'backoffice.customers.none_archived',
                                            )}
                                        </p>
                                    ) : (
                                        <EmptyState
                                            icon={UserRound}
                                            title={t(
                                                'backoffice.customers.none',
                                            )}
                                            description={t(
                                                'backoffice.customers.none_hint',
                                            )}
                                            action={
                                                <Button asChild>
                                                    <Link
                                                        href={customers.create()}
                                                    >
                                                        <Plus />
                                                        {t(
                                                            'backoffice.customers.add',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {list.map((customer) => (
                                <TableRow
                                    key={customer.id}
                                    data-test="customer-row"
                                >
                                    <Td first>
                                        <div className="flex items-center gap-3">
                                            <InitialsTile
                                                id={customer.id}
                                                name={customer.name}
                                            />
                                            <div className="min-w-0">
                                                <Link
                                                    href={customers.show(
                                                        customer.id,
                                                    )}
                                                    className="font-medium text-foreground hover:text-primary"
                                                >
                                                    {customer.name}
                                                </Link>
                                                <div className="text-[0.8125rem] whitespace-nowrap text-muted-foreground tabular-nums">
                                                    {customer.phone}
                                                </div>
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        {customer.group ?? '—'}
                                        {customer.level && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {customer.level}
                                            </div>
                                        )}
                                    </Td>
                                    <Td className="text-right whitespace-nowrap tabular-nums">
                                        {customer.spend
                                            ? `${customer.spend.currency} ${customer.spend.amount}`
                                            : t('backoffice.customers.never')}
                                    </Td>
                                    <Td className="whitespace-nowrap">
                                        {customer.last_at
                                            ? formatMoment(customer.last_at)
                                            : t('backoffice.customers.never')}
                                    </Td>
                                    <Td>
                                        <span
                                            className={cn(
                                                'inline-flex items-center gap-1.5',
                                                !customer.consents_messages &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            <MessageCircle className="size-4" />
                                            {customer.consents_messages
                                                ? t(
                                                      'backoffice.customers.messages_on',
                                                  )
                                                : t(
                                                      'backoffice.customers.messages_off',
                                                  )}
                                        </span>
                                    </Td>
                                    <Td last className="text-right">
                                        <RowActions
                                            label={t(
                                                'backoffice.table.more_actions',
                                                { name: customer.name },
                                            )}
                                            test={`menu-customer-${customer.id}`}
                                            archive={
                                                customer.archived
                                                    ? undefined
                                                    : {
                                                          url: customers.archive.url(
                                                              customer.id,
                                                          ),
                                                          errorKey: 'customer',
                                                          title: t(
                                                              'backoffice.customers.archive_title',
                                                              {
                                                                  name: customer.name,
                                                              },
                                                          ),
                                                          description: t(
                                                              'backoffice.customers.archive_description',
                                                          ),
                                                      }
                                            }
                                        >
                                            <DropdownMenuItem asChild>
                                                <Link
                                                    href={customers.show(
                                                        customer.id,
                                                    )}
                                                >
                                                    <Eye />
                                                    {t(
                                                        'backoffice.common.view',
                                                    )}
                                                </Link>
                                            </DropdownMenuItem>
                                            <DropdownMenuItem asChild>
                                                <Link
                                                    href={customers.edit(
                                                        customer.id,
                                                    )}
                                                >
                                                    <SquarePen />
                                                    {t(
                                                        'backoffice.common.edit',
                                                    )}
                                                </Link>
                                            </DropdownMenuItem>
                                            {customer.archived && (
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        router.post(
                                                            customers.restore.url(
                                                                customer.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <ArchiveRestore />
                                                    {t(
                                                        'backoffice.customers.restore',
                                                    )}
                                                </DropdownMenuItem>
                                            )}
                                        </RowActions>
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

Customers.layout = {
    breadcrumbs: [
        { title: 'backoffice.customers.title', href: customers.index() },
    ],
};
