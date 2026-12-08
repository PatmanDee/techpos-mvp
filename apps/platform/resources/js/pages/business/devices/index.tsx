import { Head } from '@inertiajs/react';
import { Smartphone } from 'lucide-react';
import { ConfirmAction } from '@/components/confirm-action';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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

export default function Devices({ devices: list }: { devices: Device[] }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.devices.title')} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('backoffice.devices.title')}
                    description={t('backoffice.devices.description')}
                />

                {list.length === 0 ? (
                    <div className="flex items-center gap-3 rounded-lg bg-card p-6 text-[0.9375rem] text-muted-foreground shadow-card">
                        <Smartphone className="size-5 shrink-0" />
                        {t('backoffice.devices.none')}
                    </div>
                ) : (
                    <div className="divide-y rounded-lg bg-card shadow-card">
                        {list.map((device) => (
                            <div
                                key={device.id}
                                className="flex flex-wrap items-center gap-x-6 gap-y-2 px-6 py-4"
                                data-test={`device-${device.code}`}
                            >
                                <div className="min-w-56 flex-1">
                                    <div className="flex items-center gap-2 font-medium">
                                        {device.name}
                                        <Badge
                                            variant="outline"
                                            className="font-mono"
                                        >
                                            {device.receipt_prefix}
                                        </Badge>
                                    </div>
                                    <div className="text-sm text-muted-foreground">
                                        {device.counter
                                            ? `${device.shop} · ${device.counter}`
                                            : device.shop}
                                        {' · '}
                                        {device.platform} {device.app_version}
                                    </div>
                                    <div className="text-sm text-muted-foreground">
                                        {device.last_sync_at
                                            ? t(
                                                  'backoffice.devices.last_sync',
                                                  {
                                                      when:
                                                          when(
                                                              device.last_sync_at,
                                                          ) ?? '',
                                                  },
                                              )
                                            : t(
                                                  'backoffice.devices.never_synced',
                                              )}
                                        {device.registered_by &&
                                            ` · ${t(
                                                'backoffice.devices.registered_by',
                                                {
                                                    name: device.registered_by,
                                                },
                                            )}`}
                                    </div>
                                </div>

                                {device.active ? (
                                    <ConfirmAction
                                        url={devices.deactivate.url(device.id)}
                                        errorKey="device"
                                        title={t(
                                            'backoffice.devices.deactivate_title',
                                            { name: device.name },
                                        )}
                                        description={t(
                                            'backoffice.devices.deactivate_description',
                                        )}
                                        confirmLabel={t(
                                            'backoffice.devices.deactivate',
                                        )}
                                        test={`deactivate-${device.code}`}
                                        trigger={
                                            <Button variant="outline" size="sm">
                                                {t(
                                                    'backoffice.devices.deactivate',
                                                )}
                                            </Button>
                                        }
                                    />
                                ) : (
                                    <Badge variant="outline">
                                        {t('backoffice.devices.deactivated', {
                                            when:
                                                when(device.deactivated_at) ??
                                                '',
                                        })}
                                    </Badge>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

Devices.layout = {
    breadcrumbs: [{ title: 'backoffice.devices.title', href: index() }],
};
