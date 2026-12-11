import { Head, Link, router } from '@inertiajs/react';
import {
    ArchiveRestore,
    PackagePlus,
    Plus,
    Search,
    SquarePen,
    Truck,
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
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { create as receiveStock } from '@/routes/business/stock/receipts';
import suppliers from '@/routes/business/suppliers';

type Supplier = {
    id: string;
    name: string;
    contact_name: string | null;
    phone: string | null;
    whatsapp: string | null;
    email: string | null;
    terms_days: number | null;
    currency: string | null;
    archived: boolean;
};

type Filters = { status: 'active' | 'archived'; q: string | null };

type Props = {
    suppliers: Supplier[];
    pagination: Pagination;
    filters: Filters;
    sort: Sort;
    counts: { active: number; archived: number };
};

/**
 * SUP-01, ADR 0028: who stock is bought from. Active or archived, searched
 * by name or contact, 25 to a page. Edit, receive from them and archive
 * (or restore) are in each "⋮" menu.
 */
export default function Suppliers({
    suppliers: list,
    pagination,
    filters,
    sort,
    counts,
}: Props) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const [q, setQ] = useState(filters.q ?? '');
    const archived = filters.status === 'archived';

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
            <Head title={t('backoffice.suppliers.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.suppliers.title')}
                    description={t('backoffice.suppliers.description')}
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
                                    })}
                                    role="tab"
                                    aria-selected={filters.status === status}
                                    className={cn(
                                        'rounded px-3 py-1.5 text-[0.875rem] font-medium transition-colors',
                                        filters.status === status
                                            ? 'bg-primary text-primary-foreground'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                    data-test={`suppliers-${status}`}
                                >
                                    {t(`backoffice.suppliers.${status}`)} (
                                    {counts[status]})
                                </Link>
                            ))}
                        </div>
                        <form onSubmit={search} className="w-full sm:w-72">
                            <Input
                                icon={Search}
                                type="search"
                                placeholder={t('backoffice.suppliers.search')}
                                aria-label={t('backoffice.suppliers.search')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </form>
                        <Button
                            asChild
                            className="sm:ml-auto"
                            data-test="add-supplier"
                        >
                            <Link href={suppliers.create()}>
                                <Plus />
                                {t('backoffice.suppliers.add')}
                            </Link>
                        </Button>
                    </div>

                    <DataTable>
                        <TableHead>
                            <SortTh column="name" sort={sort} first>
                                {t('backoffice.suppliers.columns.name')}
                            </SortTh>
                            <Th>{t('backoffice.suppliers.columns.contact')}</Th>
                            <Th>
                                {t('backoffice.suppliers.columns.whatsapp')}
                            </Th>
                            <SortTh column="terms_days" sort={sort}>
                                {t('backoffice.suppliers.columns.terms')}
                            </SortTh>
                            <Th>
                                {t('backoffice.suppliers.columns.currency')}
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
                                    {filters.q ? (
                                        <EmptyState
                                            icon={Search}
                                            tone="bg-secondary text-secondary-foreground"
                                            title={t(
                                                'backoffice.suppliers.none_found',
                                            )}
                                            description={t(
                                                'backoffice.suppliers.none_found_hint',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link
                                                        href={suppliers.index()}
                                                    >
                                                        {t(
                                                            'backoffice.suppliers.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : archived ? (
                                        <p className="py-6 text-muted-foreground">
                                            {t(
                                                'backoffice.suppliers.none_archived',
                                            )}
                                        </p>
                                    ) : (
                                        <EmptyState
                                            icon={Truck}
                                            title={t(
                                                'backoffice.suppliers.none',
                                            )}
                                            description={t(
                                                'backoffice.suppliers.none_hint',
                                            )}
                                            action={
                                                <Button asChild>
                                                    <Link
                                                        href={suppliers.create()}
                                                    >
                                                        <Plus />
                                                        {t(
                                                            'backoffice.suppliers.add',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {list.map((supplier) => (
                                <TableRow
                                    key={supplier.id}
                                    data-test="supplier-row"
                                >
                                    <Td first>
                                        <div className="flex items-center gap-3">
                                            <InitialsTile
                                                id={supplier.id}
                                                name={supplier.name}
                                            />
                                            <div className="min-w-0">
                                                <Link
                                                    href={suppliers.edit(
                                                        supplier.id,
                                                    )}
                                                    className="font-medium text-foreground hover:text-primary"
                                                >
                                                    {supplier.name}
                                                </Link>
                                                {supplier.email && (
                                                    <div className="truncate text-[0.8125rem] text-muted-foreground">
                                                        {supplier.email}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        {supplier.contact_name ?? '—'}
                                        {supplier.phone && (
                                            <div className="text-[0.8125rem] whitespace-nowrap text-muted-foreground">
                                                {supplier.phone}
                                            </div>
                                        )}
                                    </Td>
                                    <Td className="whitespace-nowrap tabular-nums">
                                        {supplier.whatsapp ?? '—'}
                                    </Td>
                                    <Td className="whitespace-nowrap">
                                        {supplier.terms_days === null
                                            ? t('backoffice.suppliers.no_terms')
                                            : t(
                                                  'backoffice.suppliers.terms_days',
                                                  {
                                                      count: supplier.terms_days,
                                                  },
                                              )}
                                    </Td>
                                    <Td>{supplier.currency ?? '—'}</Td>
                                    <Td last className="text-right">
                                        <RowActions
                                            label={t(
                                                'backoffice.table.more_actions',
                                                { name: supplier.name },
                                            )}
                                            test={`menu-supplier-${supplier.id}`}
                                            archive={
                                                supplier.archived
                                                    ? undefined
                                                    : {
                                                          url: suppliers.archive.url(
                                                              supplier.id,
                                                          ),
                                                          errorKey: 'supplier',
                                                          title: t(
                                                              'backoffice.suppliers.archive_title',
                                                              {
                                                                  name: supplier.name,
                                                              },
                                                          ),
                                                          description: t(
                                                              'backoffice.suppliers.archive_description',
                                                          ),
                                                      }
                                            }
                                        >
                                            <DropdownMenuItem asChild>
                                                <Link
                                                    href={suppliers.edit(
                                                        supplier.id,
                                                    )}
                                                >
                                                    <SquarePen />
                                                    {t(
                                                        'backoffice.common.edit',
                                                    )}
                                                </Link>
                                            </DropdownMenuItem>
                                            {supplier.archived ? (
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        router.post(
                                                            suppliers.restore.url(
                                                                supplier.id,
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
                                                        'backoffice.suppliers.restore',
                                                    )}
                                                </DropdownMenuItem>
                                            ) : (
                                                <DropdownMenuItem asChild>
                                                    <Link
                                                        href={receiveStock({
                                                            query: {
                                                                supplier_id:
                                                                    supplier.id,
                                                            },
                                                        })}
                                                    >
                                                        <PackagePlus />
                                                        {t(
                                                            'backoffice.suppliers.receive',
                                                        )}
                                                    </Link>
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

Suppliers.layout = {
    breadcrumbs: [
        { title: 'backoffice.suppliers.title', href: suppliers.index() },
    ],
};
