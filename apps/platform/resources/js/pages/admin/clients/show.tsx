import { Head, useForm } from '@inertiajs/react';
import { Copy, KeyRound } from 'lucide-react';
import { ClientLicence } from '@/components/client-licence';
import type {
    LicenceDetail,
    LicenceVersion,
} from '@/components/client-licence';
import { OwnerStatus } from '@/components/client-owner-status';
import type { ClientSummary } from '@/components/client-owner-status';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import type { AddOnOption, PlanOption } from '@/components/licence-fields';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTrans } from '@/hooks/use-trans';
import clients, { index } from '@/routes/admin/clients';

type Props = {
    client: ClientSummary & {
        trading_name: string | null;
        business_type: string;
        vat_registered: boolean;
        base_currency: string;
        licence: LicenceDetail;
        usage: Record<
            'shops' | 'devices' | 'staff',
            { used: number; max: number | null }
        >;
        monthly: string;
    };
    history: LicenceVersion[];
    plans: PlanOption[];
    addOns: AddOnOption[];
    defaultGraceDays: number;
    firstPassword: {
        name: string;
        phone: string | null;
        password: string;
        expires_at: string | null;
    } | null;
};

/**
 * ADR 0015, ADR 0016, ADR 0024: one client. The first password when one was
 * just issued, the licence (with what its words mean), the owner and the
 * business.
 */
export default function ShowClient({
    client,
    firstPassword,
    history,
    plans,
    addOns,
    defaultGraceDays,
}: Props) {
    const { t } = useTrans();
    const form = useForm({});
    const [copied, copy] = useClipboard();

    return (
        <>
            <Head title={client.name} />

            <div className="w-full max-w-4xl space-y-6 px-4 py-6">
                <Heading
                    title={client.name}
                    description={`${client.business_type} · ${client.base_currency}`}
                />

                {firstPassword && (
                    <Alert data-test="first-password">
                        <KeyRound />
                        <AlertTitle>
                            {t('admin.show.first_password_title')}
                        </AlertTitle>
                        <AlertDescription className="space-y-3">
                            <p>
                                {t('admin.show.first_password_hint', {
                                    name: firstPassword.name,
                                    phone: firstPassword.phone ?? '',
                                })}
                            </p>
                            <div className="flex flex-wrap items-center gap-3">
                                <code className="rounded-md bg-muted px-3 py-2 font-mono text-lg font-semibold break-all text-foreground">
                                    {firstPassword.password}
                                </code>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        void copy(firstPassword.password)
                                    }
                                >
                                    <Copy />
                                    {copied
                                        ? t('admin.show.copied')
                                        : t('admin.show.copy')}
                                </Button>
                            </div>
                            {firstPassword.expires_at && (
                                <p>
                                    {t('admin.show.first_password_expires', {
                                        when: new Date(
                                            firstPassword.expires_at,
                                        ).toLocaleDateString(undefined, {
                                            dateStyle: 'medium',
                                        }),
                                    })}
                                </p>
                            )}
                        </AlertDescription>
                    </Alert>
                )}

                <Hint>{t('admin.show.licence_hint')}</Hint>

                <ClientLicence
                    client={client}
                    history={history}
                    plans={plans}
                    addOns={addOns}
                    defaultGraceDays={defaultGraceDays}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.show.owner')}</CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div className="font-medium">
                                {client.owner?.name ??
                                    t('admin.clients.no_owner')}
                            </div>
                            <div className="text-sm text-muted-foreground">
                                {client.owner?.phone}
                            </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-3">
                            <OwnerStatus owner={client.owner} />
                            {client.owner && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={form.processing}
                                    onClick={() =>
                                        form.post(
                                            clients.firstPassword.url(
                                                client.id,
                                            ),
                                        )
                                    }
                                    data-test="issue-first-password"
                                >
                                    {form.processing && <Spinner />}
                                    {t('admin.show.issue_first_password')}
                                </Button>
                            )}
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.show.business')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
                            <dt className="text-muted-foreground">
                                {t('admin.show.shops')}
                            </dt>
                            <dd>{client.shops}</dd>
                            <dt className="text-muted-foreground">
                                {t('admin.show.devices')}
                            </dt>
                            <dd>{client.devices}</dd>
                            <dt className="text-muted-foreground">
                                {t('admin.show.vat')}
                            </dt>
                            <dd>
                                {client.vat_registered
                                    ? t('admin.show.vat_registered')
                                    : t('admin.show.not_vat_registered')}
                            </dd>
                        </dl>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

ShowClient.layout = {
    breadcrumbs: [{ title: 'admin.clients.title', href: index() }],
};
