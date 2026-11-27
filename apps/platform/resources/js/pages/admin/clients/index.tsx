import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { OwnerStatus } from '@/components/client-owner-status';
import type { ClientSummary } from '@/components/client-owner-status';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import clients, { index } from '@/routes/admin/clients';

export default function Clients({
    clients: list,
}: {
    clients: ClientSummary[];
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('admin.clients.title')} />

            <div className="w-full max-w-5xl space-y-6 px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={t('admin.clients.title')}
                        description={t('admin.clients.description', {
                            count: list.length,
                        })}
                    />
                    <Button asChild data-test="add-client">
                        <Link href={clients.create()}>
                            <Plus />
                            {t('admin.clients.add')}
                        </Link>
                    </Button>
                </div>

                {list.length === 0 ? (
                    <p className="rounded-md border border-dashed p-6 text-sm text-muted-foreground">
                        {t('admin.clients.none')}
                    </p>
                ) : (
                    <div className="divide-y rounded-md border">
                        {list.map((client) => (
                            <Link
                                key={client.id}
                                href={clients.show(client.id)}
                                className="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3 hover:bg-muted/50"
                            >
                                <div className="min-w-56 flex-1">
                                    <div className="font-medium">
                                        {client.name}
                                    </div>
                                    <div className="text-sm text-muted-foreground">
                                        {client.owner
                                            ? `${client.owner.name} · ${client.owner.phone ?? ''}`
                                            : t('admin.clients.no_owner')}
                                    </div>
                                </div>
                                <div className="text-sm text-muted-foreground">
                                    {t('admin.clients.shops', {
                                        count: client.shops,
                                    })}
                                    {' · '}
                                    {t('admin.clients.devices', {
                                        count: client.devices,
                                    })}
                                </div>
                                <OwnerStatus owner={client.owner} />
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
