import { Head } from '@inertiajs/react';
import { Ban, CloudOff, Smartphone } from 'lucide-react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import {
    DataTable,
    EmptyRow,
    IconTile,
    RowMenu,
    SortTh,
    SummaryFigures,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    usePageHref,
} from '@/components/data-table';
import type { Pagination, Sort } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTrans } from '@/hooks/use-trans';
import devices, { index } from '@/routes/business/devices';

type Device = {
    id: string;
    name: string;
    code: string;
    receipt_prefix: string;
    shop: string;
    counter: string | null;
    platform: string;
    app_version: string;
    active: boolean;
    last_sync_at: string | null;
    registered_by: string | null;
    registered_at: string | null;
    deactivated_at: string | null;
};

function when(iso: string | null): string | null {
    return iso === null
        ? null
        : new Date(iso).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          });
}

/**
 * DEV-01, DEV-03: the till phones registered to the business, 25 to a page
 * (or the chosen size), with figures above and sortable columns (ADR 0024).
 */
export default function Devices({
    devices: list,
    pagination,
    sort,
    summary,
}: {
    devices: Device[];
    pagination: Pagination;
    sort: Sort;
    summary: { active: number; not_synced: number; deactivated: number };
}) {
    const { t } = useTrans();
    const pageHref = usePageHref();

    return (
        <>
            <Head title={t('backoffice.devices.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.devices.title')}
                    description={t('backoffice.devices.description')}
                    hint={t('backoffice.devices.sync_term')}
                />

                <SummaryFigures
                    figures={[
                        {
                            key: 'active',
                            label: t('backoffice.devices.summary.active'),
                            value: summary.active,
                            icon: Smartphone,
                            tone: 'bg-info/16 text-info',
                        },
                        {
                            key: 'not_synced',
                            label: t('backoffice.devices.summary.not_synced'),
                            hint: t(
                                'backoffice.devices.summary.not_synced_hint',
                            ),
                            value: summary.not_synced,
                            icon: CloudOff,
                            tone: 'bg-warning/16 text-warning',
                        },
                        {
                            key: 'deactivated',
                            label: t('backoffice.devices.summary.deactivated'),
                            value: summary.deactivated,
                            icon: Ban,
                            tone: 'bg-secondary text-secondary-foreground',
                        },
                    ]}
                />

                <Card className="gap-0 py-0">
                    <DataTable>
                        <TableHead>
                            <SortTh column="name" sort={sort} first>
                                {t('backoffice.devices.columns.device')}
                            </SortTh>
                            <SortTh column="shop" sort={sort}>
                                {t('backoffice.devices.columns.shop')}
                            </SortTh>
                            <SortTh column="synced" sort={sort}>
                                {t('backoffice.devices.columns.sync')}
                            </SortTh>
                            <Th last className="text-right">
                                {t('backoffice.devices.columns.status')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={4}>
                                    <EmptyState
                                        icon={Smartphone}
                                        tone="bg-info/16 text-info"
                                        title={t('backoffice.devices.none')}
                                        description={t(
                                            'backoffice.devices.none_hint',
                                        )}
                                        action={
                                            <ol className="space-y-2 text-left text-[0.9375rem]">
                                                {(
                                                    [
                                                        'install',
                                                        'sign_in',
                                                        'place',
                                                    ] as const
                                                ).map((step, i) => (
                                                    <li
                                                        key={step}
                                                        className="flex gap-3"
                                                    >
                                                        <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-primary/16 text-[0.8125rem] font-semibold text-primary">
                                                            {i + 1}
                                                        </span>
                                                        {t(
                                                            `backoffice.devices.how.${step}`,
                                                        )}
                                                    </li>
                                                ))}
                                            </ol>
                                        }
                                    />
                                </EmptyRow>
                            )}
                            {list.map((device) => (
                                <TableRow
                                    key={device.id}
                                    data-test={`device-${device.code}`}
                                >
                                    <Td first>
                                        <div className="flex items-center gap-3">
                                            <IconTile
                                                icon={Smartphone}
                                                tone={
                                                    device.active
                                                        ? 'bg-info/16 text-info'
                                                        : 'bg-secondary text-secondary-foreground'
                                                }
                                            />
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-2 font-medium">
                                                    {device.name}
                                                    <Badge
                                                        variant="secondary"
                                                        className="font-mono"
                                                    >
                                                        {device.receipt_prefix}
                                                    </Badge>
                                                </div>
                                                <div className="text-[0.8125rem] text-muted-foreground">
                                                    {device.platform}{' '}
                                                    {device.app_version}
                                                </div>
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        {device.shop}
                                        {device.counter && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {device.counter}
                                            </div>
                                        )}
                                    </Td>
                                    <Td>
                                        {device.last_sync_at
                                            ? when(device.last_sync_at)
                                            : t(
                                                  'backoffice.devices.never_synced',
                                              )}
                                        {device.registered_by && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    'backoffice.devices.registered_by',
                                                    {
                                                        name: device.registered_by,
                                                    },
                                                )}
                                            </div>
                                        )}
                                    </Td>
                                    <Td last>
                                        <div className="flex items-center justify-end gap-2">
                                            {device.active ? (
                                                <>
                                                    <Badge variant="success">
                                                        {t(
                                                            'backoffice.devices.active',
                                                        )}
                                                    </Badge>
                                                    <DeviceMenu
                                                        device={device}
                                                    />
                                                </>
                                            ) : (
                                                <Badge variant="secondary">
                                                    {t(
                                                        'backoffice.devices.deactivated',
                                                        {
                                                            when:
                                                                when(
                                                                    device.deactivated_at,
                                                                ) ?? '',
                                                        },
                                                    )}
                                                </Badge>
                                            )}
                                        </div>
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

/** The row's "⋮" menu: deactivate a lost or stolen device. */
function DeviceMenu({ device }: { device: Device }) {
    const { t } = useTrans();
    const [asking, setAsking] = useState(false);

    return (
        <>
            <RowMenu
                label={t('backoffice.table.more_actions', {
                    name: device.name,
                })}
                test={`menu-${device.code}`}
            >
                <DropdownMenuItem
                    variant="destructive"
                    onSelect={() => setAsking(true)}
                >
                    <Ban />
                    {t('backoffice.devices.deactivate')}
                </DropdownMenuItem>
            </RowMenu>
            <ConfirmAction
                url={devices.deactivate.url(device.id)}
                open={asking}
                onOpenChange={setAsking}
                errorKey="device"
                title={t('backoffice.devices.deactivate_title', {
                    name: device.name,
                })}
                description={t('backoffice.devices.deactivate_description')}
                confirmLabel={t('backoffice.devices.deactivate')}
                test={`deactivate-${device.code}`}
            />
        </>
    );
}

Devices.layout = {
    breadcrumbs: [{ title: 'backoffice.devices.title', href: index() }],
};
