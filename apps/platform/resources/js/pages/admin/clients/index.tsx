import { Head, Link } from '@inertiajs/react';
import {
    Building2,
    CalendarClock,
    ChevronRight,
    Hourglass,
    Plus,
    Search,
    ShieldOff,
} from 'lucide-react';
import { DaysLeft, OwnerStatus } from '@/components/client-owner-status';
import type { ClientSummary } from '@/components/client-owner-status';
import {
    DataTable,
    EmptyRow,
    InitialsTile,
    SummaryFigures,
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
import { LicenceStatusBadge } from '@/components/licence-status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { cn } from '@/lib/utils';
import clients, { index } from '@/routes/admin/clients';

type Filter = 'ending_soon' | 'grace' | 'suspended';

type Props = {
    clients: ClientSummary[];
    pagination: Pagination;
    filter: Filter | null;
    counts: Record<'all' | Filter, number>;
    endingSoonDays: number;
};

/**
 * ADR 0015, ADR 0016, ADR 0024: the operator's clients, 25 to a page, with
 * figures for the whole list above, filters, and an empty state that says
 * what a client is and how to add one.
 */
export default function Clients({
    clients: list,
    pagination,
    filter,
    counts,
    endingSoonDays,
}: Props) {
    const { t } = useTrans();
    const pageHref = usePageHref();
    // A filter keeps the rows-per-page the operator chose.
    const listHref = useListHref();

    const filters: { key: Filter | null; label: string }[] = [
        { key: null, label: t('admin.clients.filters.all') },
        {
            key: 'ending_soon',
            label: t('admin.clients.filters.ending_soon', {
                days: endingSoonDays,
            }),
        },
        { key: 'grace', label: t('admin.clients.filters.grace') },
        { key: 'suspended', label: t('admin.clients.filters.suspended') },
    ];

    return (
        <>
            <Head title={t('admin.clients.title')} />

            <div className="w-full space-y-6 px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0 flex-1 basis-72">
                        <Heading
                            title={t('admin.clients.title')}
                            description={t('admin.clients.description')}
                        />
                        <Hint className="-mt-3">
                            {t('admin.clients.licence_hint')}
                        </Hint>
                    </div>
                    <Button asChild data-test="add-client">
                        <Link href={clients.create()}>
                            <Plus />
                            {t('admin.clients.add')}
                        </Link>
                    </Button>
                </div>

                <SummaryFigures
                    figures={[
                        {
                            key: 'all',
                            label: t('admin.clients.summary.all'),
                            value: counts.all,
                            icon: Building2,
                            tone: 'bg-primary/16 text-primary',
                        },
                        {
                            key: 'ending_soon',
                            label: t('admin.clients.summary.ending_soon', {
                                days: endingSoonDays,
                            }),
                            value: counts.ending_soon,
                            icon: CalendarClock,
                            tone: 'bg-info/16 text-info',
                        },
                        {
                            key: 'grace',
                            label: t('admin.clients.summary.grace'),
                            value: counts.grace,
                            icon: Hourglass,
                            tone: 'bg-warning/16 text-warning',
                        },
                        {
                            key: 'suspended',
                            label: t('admin.clients.summary.suspended'),
                            value: counts.suspended,
                            icon: ShieldOff,
                            tone: 'bg-destructive/16 text-destructive',
                        },
                    ]}
                />

                <Card className="gap-0 py-0">
                    <div className="flex flex-wrap items-center gap-3 px-6 py-4">
                        <nav
                            className="flex flex-wrap gap-2"
                            data-test="client-filters"
                        >
                            {filters.map((item) => (
                                <Link
                                    key={item.key ?? 'all'}
                                    href={listHref({ filter: item.key })}
                                    preserveScroll
                                    className={cn(
                                        'inline-flex h-[2.375rem] items-center gap-2 rounded-md px-4 text-[0.9375rem] font-medium transition-colors',
                                        filter === item.key
                                            ? 'bg-primary text-primary-foreground shadow-[var(--primary-shadow)]'
                                            : 'hover:bg-primary/8 hover:text-primary',
                                    )}
                                    data-test={`filter-${item.key ?? 'all'}`}
                                >
                                    {item.label}
                                    <span className="tabular-nums opacity-70">
                                        {counts[item.key ?? 'all']}
                                    </span>
                                </Link>
                            ))}
                        </nav>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>{t('admin.clients.columns.client')}</Th>
                            <Th>{t('admin.clients.columns.licence')}</Th>
                            <Th>{t('admin.clients.columns.health')}</Th>
                            <Th last>
                                <span className="sr-only">
                                    {t('backoffice.table.actions')}
                                </span>
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={4}>
                                    {counts.all === 0 ? (
                                        <EmptyState
                                            icon={Building2}
                                            title={t(
                                                'admin.clients.none_title',
                                            )}
                                            description={t(
                                                'admin.clients.none',
                                            )}
                                            action={
                                                <Button asChild>
                                                    <Link
                                                        href={clients.create()}
                                                    >
                                                        <Plus />
                                                        {t('admin.clients.add')}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={Search}
                                            title={t(
                                                'admin.clients.none_filtered_title',
                                            )}
                                            description={t(
                                                'admin.clients.none_filtered',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link href={index()}>
                                                        {t(
                                                            'admin.clients.show_all',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {list.map((client) => (
                                <TableRow
                                    key={client.id}
                                    data-test="client-row"
                                >
                                    <Td first>
                                        <div className="flex items-start gap-3">
                                            <InitialsTile
                                                id={client.id}
                                                name={client.name}
                                            />
                                            <div className="min-w-0 space-y-1">
                                                <Link
                                                    href={clients.show(
                                                        client.id,
                                                    )}
                                                    className="font-medium hover:text-primary"
                                                >
                                                    {client.name}
                                                </Link>
                                                <div className="text-[0.8125rem] text-muted-foreground">
                                                    {client.owner
                                                        ? `${client.owner.name} · ${client.owner.phone ?? ''}`
                                                        : t(
                                                              'admin.clients.no_owner',
                                                          )}
                                                </div>
                                                <OwnerStatus
                                                    owner={client.owner}
                                                />
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        <div className="flex items-center gap-2">
                                            <span className="font-medium">
                                                {client.plan}
                                            </span>
                                            <LicenceStatusBadge
                                                status={client.status}
                                                group="admin"
                                            />
                                        </div>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            <DaysLeft client={client} />
                                        </div>
                                    </Td>
                                    <Td className="text-[0.8125rem] text-muted-foreground">
                                        <div className="text-[0.9375rem] text-foreground">
                                            {t('admin.clients.shops', {
                                                count: client.shops,
                                            })}
                                            {' · '}
                                            {t('admin.clients.devices', {
                                                count: client.health.devices,
                                            })}
                                            {' · '}
                                            {t('admin.clients.staff', {
                                                count: client.health.staff,
                                            })}
                                        </div>
                                        <div>
                                            {client.health.last_sync_at
                                                ? t('admin.clients.last_sync', {
                                                      when: formatMoment(
                                                          client.health
                                                              .last_sync_at,
                                                      ),
                                                  })
                                                : t(
                                                      'admin.clients.never_synced',
                                                  )}
                                        </div>
                                        <div>
                                            {client.health.last_seen_at
                                                ? t('admin.clients.last_seen', {
                                                      when: formatMoment(
                                                          client.health
                                                              .last_seen_at,
                                                      ),
                                                  })
                                                : t('admin.clients.never_seen')}
                                        </div>
                                    </Td>
                                    <Td last className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-9"
                                            asChild
                                        >
                                            <Link
                                                href={clients.show(client.id)}
                                                aria-label={t(
                                                    'admin.clients.open',
                                                    { name: client.name },
                                                )}
                                            >
                                                <ChevronRight className="size-5" />
                                            </Link>
                                        </Button>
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

Clients.layout = {
    breadcrumbs: [{ title: 'admin.clients.title', href: index() }],
};
