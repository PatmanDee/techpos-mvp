import { Head } from '@inertiajs/react';
import { Smartphone } from 'lucide-react';
import { ConfirmAction } from '@/components/confirm-action';
import {
    DataTable,
    EmptyRow,
    IconTile,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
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

/** DEV-01: the till phones registered to the business, 25 to a page. */
export default function Devices({
    devices: list,
    pagination,
}: {
    devices: Device[];
    pagination: Pagination;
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
                />

                <Card className="gap-0 py-0">
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.devices.columns.device')}
                            </Th>
                            <Th>{t('backoffice.devices.columns.shop')}</Th>
                            <Th>{t('backoffice.devices.columns.sync')}</Th>
                            <Th last className="text-right">
                                {t('backoffice.devices.columns.status')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {list.length === 0 && (
                                <EmptyRow columns={4}>
                                    {t('backoffice.devices.none')}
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
                                                    <ConfirmAction
                                                        url={devices.deactivate.url(
                                                            device.id,
                                                        )}
                                                        errorKey="device"
                                                        title={t(
                                                            'backoffice.devices.deactivate_title',
                                                            {
                                                                name: device.name,
                                                            },
                                                        )}
                                                        description={t(
                                                            'backoffice.devices.deactivate_description',
                                                        )}
                                                        confirmLabel={t(
                                                            'backoffice.devices.deactivate',
                                                        )}
                                                        test={`deactivate-${device.code}`}
                                                        trigger={
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                            >
                                                                {t(
                                                                    'backoffice.devices.deactivate',
                                                                )}
                                                            </Button>
                                                        }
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
                    <TableFooter pagination={pagination} href={pageHref} />
                </Card>
            </div>
        </>
    );
}

Devices.layout = {
    breadcrumbs: [{ title: 'backoffice.devices.title', href: index() }],
};
