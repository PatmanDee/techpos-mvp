import { useForm } from '@inertiajs/react';
import { CalendarDays, Hourglass, StickyNote } from 'lucide-react';
import type { FormEvent } from 'react';
import type { ClientSummary } from '@/components/client-owner-status';
import { DaysLeft } from '@/components/client-owner-status';
import { ConfirmAction } from '@/components/confirm-action';
import InputError from '@/components/input-error';
import { addOnLabel, planLabel } from '@/components/licence-fields';
import type { AddOnOption, PlanOption } from '@/components/licence-fields';
import { LicenceStatusBadge } from '@/components/licence-status-badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatDay, formatMoment } from '@/lib/format';
import clients from '@/routes/admin/clients';
import type { LicenceStatus } from '@/types/auth';

/** A client's current licence, as the console shows it (ADR 0016). */
export type LicenceDetail = {
    plan_id: string;
    plan: string;
    add_ons: string[];
    starts_on: string;
    ends_on: string | null;
    grace_days: number;
    grace_ends_on: string | null;
    is_trial: boolean;
    suspended_by_operator: boolean;
    status: LicenceStatus;
    days_left: number | null;
    grace_days_left: number | null;
    modules: string[];
};

export type LicenceVersion = {
    version: number;
    change: string;
    plan: string;
    add_ons: string[];
    ends_on: string | null;
    grace_days: number;
    suspended: boolean;
    note: string | null;
    by: string | null;
    at: string;
};

type Usage = { used: number; max: number | null };

type Client = ClientSummary & {
    licence: LicenceDetail;
    usage: Record<'shops' | 'devices' | 'staff', Usage>;
    monthly: string;
};

/**
 * ADR 0016: the licence card on a client's page: status, dates, limits used
 * and health, the operator's changes (plan, add-ons, renew, suspend,
 * reactivate) and the licence history. Each change is a new version.
 */
export function ClientLicence({
    client,
    history,
    plans,
    addOns,
    defaultGraceDays,
}: {
    client: Client;
    history: LicenceVersion[];
    plans: PlanOption[];
    addOns: AddOnOption[];
    defaultGraceDays: number;
}) {
    const { t } = useTrans();
    const licence = client.licence;

    const used = (item: Usage): string =>
        item.max === null
            ? t('admin.show.used_no_limit', { used: item.used })
            : t('admin.show.used', { used: item.used, max: item.max });

    return (
        <>
            <Card data-test="licence">
                <CardHeader>
                    <CardTitle className="flex flex-wrap items-center gap-3">
                        {t('admin.show.licence')}
                        <LicenceStatusBadge
                            status={licence.status}
                            group="admin"
                        />
                    </CardTitle>
                    <CardDescription>
                        <DaysLeft client={client} />
                        {licence.suspended_by_operator && (
                            <> {t('admin.show.suspended_by_operator')}</>
                        )}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-6 md:grid-cols-2">
                    <dl className="grid grid-cols-[auto_1fr] content-start gap-x-6 gap-y-3 text-sm">
                        <dt className="text-muted-foreground">
                            {t('admin.show.plan')}
                        </dt>
                        <dd className="font-medium">{licence.plan}</dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.modules')}
                        </dt>
                        <dd>
                            {licence.modules
                                .map((key) => t(`admin.modules.${key}`))
                                .join(', ')}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.starts_on')}
                        </dt>
                        <dd>{formatDay(licence.starts_on)}</dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.ends_on')}
                        </dt>
                        <dd>
                            {licence.ends_on
                                ? formatDay(licence.ends_on)
                                : t('admin.clients.no_end')}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.grace')}
                        </dt>
                        <dd>
                            {licence.grace_ends_on
                                ? t('admin.show.grace_until', {
                                      days: licence.grace_days,
                                      date: formatDay(licence.grace_ends_on),
                                  })
                                : licence.grace_days}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.monthly')}
                        </dt>
                        <dd>
                            <span className="font-medium tabular-nums">
                                {client.monthly}
                            </span>
                            <p className="text-xs text-muted-foreground">
                                {t('admin.show.monthly_hint')}
                            </p>
                        </dd>
                    </dl>

                    <dl className="grid grid-cols-[auto_1fr] content-start gap-x-6 gap-y-3 text-sm">
                        <dt className="col-span-2 font-medium">
                            {t('admin.show.usage')}
                        </dt>
                        <dt className="text-muted-foreground">
                            {t('admin.show.shops')}
                        </dt>
                        <dd className="tabular-nums">
                            {used(client.usage.shops)}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.devices')}
                        </dt>
                        <dd className="tabular-nums">
                            {used(client.usage.devices)}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.staff')}
                        </dt>
                        <dd className="tabular-nums">
                            {used(client.usage.staff)}
                        </dd>
                        <dt className="col-span-2 pt-2 font-medium">
                            {t('admin.show.health')}
                        </dt>
                        <dt className="text-muted-foreground">
                            {t('admin.show.last_sync')}
                        </dt>
                        <dd>
                            {client.health.last_sync_at
                                ? formatMoment(client.health.last_sync_at)
                                : t('admin.show.never')}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('admin.show.last_seen')}
                        </dt>
                        <dd>
                            {client.health.last_seen_at
                                ? formatMoment(client.health.last_seen_at)
                                : t('admin.show.never')}
                        </dd>
                    </dl>
                </CardContent>
            </Card>

            <div className="grid gap-4 md:grid-cols-2">
                <ChangePlan client={client} plans={plans} />
                <AddOns client={client} addOns={addOns} />
                <Renew client={client} defaultGraceDays={defaultGraceDays} />
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {licence.suspended_by_operator
                                ? t('admin.show.reactivate')
                                : t('admin.show.suspend')}
                        </CardTitle>
                        <CardDescription>
                            {licence.suspended_by_operator
                                ? t('admin.show.reactivate_description')
                                : t('admin.show.suspend_description')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {licence.suspended_by_operator ? (
                            <ConfirmAction
                                url={clients.reactivate.url(client.id)}
                                trigger={
                                    <Button variant="outline">
                                        {t('admin.show.reactivate')}
                                    </Button>
                                }
                                title={t('admin.show.reactivate_title')}
                                description={t(
                                    'admin.show.reactivate_description',
                                )}
                                confirmLabel={t('admin.show.reactivate')}
                                errorKey="licence"
                                test="reactivate"
                            />
                        ) : (
                            <ConfirmAction
                                url={clients.suspend.url(client.id)}
                                trigger={
                                    <Button variant="destructive">
                                        {t('admin.show.suspend')}
                                    </Button>
                                }
                                title={t('admin.show.suspend_title')}
                                description={t(
                                    'admin.show.suspend_description',
                                )}
                                confirmLabel={t('admin.show.suspend')}
                                errorKey="licence"
                                test="suspend"
                            />
                        )}
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>{t('admin.show.history')}</CardTitle>
                </CardHeader>
                <CardContent>
                    <ol
                        className="divide-y text-sm"
                        data-test="licence-history"
                    >
                        {history.map((version) => (
                            <li
                                key={version.version}
                                className="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2"
                            >
                                <span className="w-8 text-muted-foreground tabular-nums">
                                    {version.version}
                                </span>
                                <span className="font-medium">
                                    {t(`admin.show.changes.${version.change}`)}
                                </span>
                                <span>
                                    {version.plan}
                                    {version.add_ons.length > 0 &&
                                        ` + ${version.add_ons.map((key) => t(`admin.modules.${key}`)).join(', ')}`}
                                </span>
                                <span className="text-muted-foreground">
                                    {version.ends_on
                                        ? t('admin.show.history_ends', {
                                              date: formatDay(version.ends_on),
                                          })
                                        : t('admin.show.history_no_end')}
                                </span>
                                <span className="text-muted-foreground">
                                    {formatMoment(version.at)}{' '}
                                    {version.by
                                        ? t('admin.show.history_by', {
                                              name: version.by,
                                          })
                                        : t('admin.show.history_system')}
                                </span>
                                {version.note && (
                                    <span className="w-full pl-11 text-muted-foreground italic">
                                        {version.note}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ol>
                </CardContent>
            </Card>
        </>
    );
}

function ChangePlan({
    client,
    plans,
}: {
    client: Client;
    plans: PlanOption[];
}) {
    const { t } = useTrans();
    const form = useForm({ plan_id: client.licence.plan_id });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(clients.plan.url(client.id), { preserveScroll: true });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('admin.show.change_plan')}</CardTitle>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    <Select
                        value={form.data.plan_id}
                        onValueChange={(plan) => form.setData('plan_id', plan)}
                    >
                        <SelectTrigger aria-label={t('admin.licence.plan')}>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {plans.map((plan) => (
                                <SelectItem key={plan.id} value={plan.id}>
                                    {planLabel(t, plan)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError
                        message={
                            form.errors.plan_id ??
                            errorOf(form.errors, 'add_ons')
                        }
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={
                            form.processing ||
                            form.data.plan_id === client.licence.plan_id
                        }
                        data-test="change-plan"
                    >
                        {form.processing && <Spinner />}
                        {t('admin.show.save_plan')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

function AddOns({ client, addOns }: { client: Client; addOns: AddOnOption[] }) {
    const { t } = useTrans();
    const form = useForm({ add_ons: client.licence.add_ons });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(clients.addOns.url(client.id), { preserveScroll: true });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('admin.licence.add_ons')}</CardTitle>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    {addOns.map((addOn) => (
                        <div
                            key={addOn.key}
                            className="flex items-center gap-3"
                        >
                            <Checkbox
                                id={`client-add-on-${addOn.key}`}
                                checked={form.data.add_ons.includes(addOn.key)}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'add_ons',
                                        checked === true
                                            ? [...form.data.add_ons, addOn.key]
                                            : form.data.add_ons.filter(
                                                  (key) => key !== addOn.key,
                                              ),
                                    )
                                }
                            />
                            <Label htmlFor={`client-add-on-${addOn.key}`}>
                                {addOnLabel(t, addOn)}
                            </Label>
                        </div>
                    ))}
                    <InputError message={errorOf(form.errors, 'add_ons')} />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing || !form.isDirty}
                        data-test="save-add-ons"
                    >
                        {form.processing && <Spinner />}
                        {t('admin.show.save_add_ons')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

function Renew({
    client,
    defaultGraceDays,
}: {
    client: Client;
    defaultGraceDays: number;
}) {
    const { t } = useTrans();
    const form = useForm({
        ends_on: '',
        grace_days: String(client.licence.grace_days ?? defaultGraceDays),
        note: '',
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(clients.renew.url(client.id), {
            preserveScroll: true,
            onSuccess: () => form.reset('ends_on', 'note'),
        });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('admin.show.renew')}</CardTitle>
                <CardDescription>{t('admin.show.renew_hint')}</CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="renew-ends-on">
                                {t('admin.licence.ends_on')}
                            </Label>
                            <Input
                                icon={CalendarDays}
                                id="renew-ends-on"
                                type="date"
                                required
                                value={form.data.ends_on}
                                onChange={(e) =>
                                    form.setData('ends_on', e.target.value)
                                }
                            />
                            <InputError message={form.errors.ends_on} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="renew-grace">
                                {t('admin.licence.grace_days')}
                            </Label>
                            <Input
                                icon={Hourglass}
                                id="renew-grace"
                                type="number"
                                min={0}
                                max={90}
                                required
                                className="w-28"
                                value={form.data.grace_days}
                                onChange={(e) =>
                                    form.setData('grace_days', e.target.value)
                                }
                            />
                            <InputError message={form.errors.grace_days} />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="renew-note">
                            {t('admin.show.note')}
                        </Label>
                        <Input
                            icon={StickyNote}
                            id="renew-note"
                            maxLength={500}
                            placeholder={t('admin.show.note_placeholder')}
                            value={form.data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                        />
                        <InputError message={form.errors.note} />
                    </div>
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-test="renew"
                    >
                        {form.processing && <Spinner />}
                        {t('admin.show.renew')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

/** The first message for a field or any of its items (add_ons.0). */
function errorOf(
    errors: Record<string, string | undefined>,
    field: string,
): string | undefined {
    return (
        errors[field] ??
        Object.entries(errors).find(([key]) => key.startsWith(`${field}.`))?.[1]
    );
}
