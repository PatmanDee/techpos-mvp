import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { DaysLeft, OwnerStatus } from '@/components/client-owner-status';
import type { ClientSummary } from '@/components/client-owner-status';
import Heading from '@/components/heading';
import { LicenceStatusBadge } from '@/components/licence-status-badge';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { cn } from '@/lib/utils';
import clients, { index } from '@/routes/admin/clients';

type Filter = 'ending_soon' | 'grace' | 'suspended';

type Props = {
    clients: ClientSummary[];
    filter: Filter | null;
    counts: Record<'all' | Filter, number>;
    endingSoonDays: number;
};

export default function Clients({
    clients: list,
    filter,
    counts,
    endingSoonDays,
}: Props) {
    const { t } = useTrans();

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

            <div className="w-full max-w-6xl space-y-6 px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={t('admin.clients.title')}
                        description={t('admin.clients.description', {
                            count: counts.all,
                        })}
                    />
                    <Button asChild data-test="add-client">
                        <Link href={clients.create()}>
                            <Plus />
                            {t('admin.clients.add')}
                        </Link>
                    </Button>
                </div>

                <nav
                    className="flex flex-wrap gap-2"
                    data-test="client-filters"
                >
                    {filters.map((item) => (
                        <Link
                            key={item.key ?? 'all'}
                            href={index({
                                query: item.key ? { filter: item.key } : {},
                            })}
                            preserveScroll
                            className={cn(
                                'rounded-full border px-3 py-1 text-sm',
                                filter === item.key
                                    ? 'border-foreground bg-foreground text-background'
                                    : 'hover:bg-muted',
                            )}
                            data-test={`filter-${item.key ?? 'all'}`}
                        >
                            {item.label}{' '}
                            <span className="tabular-nums opacity-70">
                                {counts[item.key ?? 'all']}
                            </span>
                        </Link>
                    ))}
                </nav>

                {list.length === 0 ? (
                    <p className="rounded-md border border-dashed p-6 text-sm text-muted-foreground">
                        {counts.all === 0
                            ? t('admin.clients.none')
                            : t('admin.clients.none_filtered')}
                    </p>
                ) : (
                    <div className="divide-y rounded-md border">
                        {list.map((client) => (
                            <Link
                                key={client.id}
                                href={clients.show(client.id)}
                                className="grid gap-x-6 gap-y-2 px-4 py-3 hover:bg-muted/50 md:grid-cols-[minmax(14rem,2fr)_minmax(10rem,1fr)_minmax(12rem,1.5fr)]"
                                data-test="client-row"
                            >
                                <div>
                                    <div className="font-medium">
                                        {client.name}
                                    </div>
                                    <div className="text-sm text-muted-foreground">
                                        {client.owner
                                            ? `${client.owner.name} · ${client.owner.phone ?? ''}`
                                            : t('admin.clients.no_owner')}
                                    </div>
                                    <div className="mt-1">
                                        <OwnerStatus owner={client.owner} />
                                    </div>
                                </div>
                                <div className="space-y-1 text-sm">
                                    <div className="flex items-center gap-2">
                                        <span className="font-medium">
                                            {client.plan}
                                        </span>
                                        <LicenceStatusBadge
                                            status={client.status}
                                            group="admin"
                                        />
                                    </div>
                                    <div className="text-muted-foreground">
                                        <DaysLeft client={client} />
                                    </div>
                                </div>
                                <div className="space-y-1 text-sm text-muted-foreground">
                                    <div>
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
                                            : t('admin.clients.never_synced')}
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
                                </div>
                            </Link>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

Clients.layout = {
    breadcrumbs: [{ title: 'admin.clients.title', href: index() }],
};
