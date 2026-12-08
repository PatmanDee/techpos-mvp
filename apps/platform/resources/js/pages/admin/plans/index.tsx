import { Head, useForm } from '@inertiajs/react';
import {
    Archive,
    BadgeCheck,
    Banknote,
    Building2,
    PackagePlus,
    Plus,
    Smartphone,
    Store,
    Users,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { IconTile, SummaryFigures } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import { RowActions } from '@/components/row-actions';
import InputError from '@/components/input-error';
import type { AddOnOption, PlanOption } from '@/components/licence-fields';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useDialogState } from '@/hooks/use-dialog-state';
import { useTrans } from '@/hooks/use-trans';
import addOnRoutes from '@/routes/admin/add-ons';
import plansRoutes, { index } from '@/routes/admin/plans';

/** Field icons (vertical form with icons). */
const LIMIT_ICONS = {
    max_shops: Store,
    max_devices: Smartphone,
    max_staff: Users,
} as const;

type Plan = PlanOption & { archived: boolean; clients: number };

type Props = {
    plans: Plan[];
    addOns: AddOnOption[];
    /** Modules a plan may bundle; Core is always in, add-ons are separate. */
    modules: { key: string }[];
};

/**
 * ADR 0016, ADR 0024: plans (modules, limits, USD price per shop a month)
 * and the add-on prices. Prices are typed as decimals and stored in cents.
 * Figures above, a card per plan with Edit and Archive in its "⋮" menu, and
 * archived plans at the end.
 */
export default function Plans({ plans, addOns, modules }: Props) {
    const { t } = useTrans();
    const [adding, setAdding] = useState(false);
    const active = plans.filter((plan) => !plan.archived);
    const archived = plans.filter((plan) => plan.archived);
    const clientCount = plans.reduce((sum, plan) => sum + plan.clients, 0);

    return (
        <>
            <Head title={t('admin.plans.title')} />

            <div className="w-full max-w-5xl space-y-6 px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0 flex-1 basis-72">
                        <Heading
                            title={t('admin.plans.title')}
                            description={t('admin.plans.description')}
                        />
                        <Hint className="-mt-3">{t('admin.plans.hint')}</Hint>
                    </div>
                    <Button
                        onClick={() => setAdding(true)}
                        data-test="add-plan"
                    >
                        <Plus />
                        {t('admin.plans.add')}
                    </Button>
                    <PlanDialog
                        modules={modules}
                        open={adding}
                        onOpenChange={setAdding}
                    />
                </div>

                <SummaryFigures
                    figures={[
                        {
                            key: 'plans',
                            label: t('admin.plans.summary.plans'),
                            value: active.length,
                            icon: BadgeCheck,
                            tone: 'bg-primary/16 text-primary',
                        },
                        {
                            key: 'clients',
                            label: t('admin.plans.summary.clients'),
                            value: clientCount,
                            icon: Building2,
                            tone: 'bg-info/16 text-info',
                        },
                        {
                            key: 'add_ons',
                            label: t('admin.plans.summary.add_ons'),
                            value: addOns.length,
                            icon: PackagePlus,
                            tone: 'bg-success/16 text-success',
                        },
                        {
                            key: 'archived',
                            label: t('admin.plans.summary.archived'),
                            value: archived.length,
                            icon: Archive,
                            tone: 'bg-secondary text-secondary-foreground',
                        },
                    ]}
                />

                {active.length === 0 ? (
                    <Card className="gap-0 py-0">
                        <EmptyState
                            icon={BadgeCheck}
                            title={t('admin.plans.none_title')}
                            description={t('admin.plans.none')}
                            action={
                                <Button onClick={() => setAdding(true)}>
                                    <Plus />
                                    {t('admin.plans.add')}
                                </Button>
                            }
                        />
                    </Card>
                ) : (
                    <div className="grid items-start gap-6 md:grid-cols-2">
                        {active.map((plan) => (
                            <PlanCard
                                key={plan.id}
                                plan={plan}
                                modules={modules}
                            />
                        ))}
                    </div>
                )}

                {archived.length > 0 && (
                    <Card className="gap-0 py-0">
                        <CardHeader className="py-5">
                            <CardTitle className="text-base">
                                {t('admin.plans.archived')}
                            </CardTitle>
                            <CardDescription>
                                {t('admin.plans.archived_hint')}
                            </CardDescription>
                        </CardHeader>
                        <ul className="divide-y border-t">
                            {archived.map((plan) => (
                                <li
                                    key={plan.id}
                                    className="flex flex-wrap items-center gap-x-3 gap-y-1 px-6 py-3 text-[0.9375rem] text-muted-foreground"
                                    data-test={`plan-${plan.key}`}
                                >
                                    <BadgeCheck className="size-4 shrink-0" />
                                    <span className="text-foreground">
                                        {plan.name}
                                    </span>
                                    <span className="tabular-nums">
                                        USD {plan.price}
                                    </span>
                                    <span className="text-[0.8125rem]">
                                        {t('admin.plans.clients', {
                                            count: plan.clients,
                                        })}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.plans.add_ons')}</CardTitle>
                        <CardDescription>
                            {t('admin.plans.add_ons_description')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="divide-y">
                        {addOns.length === 0 ? (
                            <p className="py-3 text-[0.9375rem] text-muted-foreground">
                                {t('admin.plans.no_add_ons')}
                            </p>
                        ) : (
                            addOns.map((addOn) => (
                                <AddOnPrice key={addOn.key} addOn={addOn} />
                            ))
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

function PlanCard({
    plan,
    modules,
}: {
    plan: Plan;
    modules: { key: string }[];
}) {
    const { t } = useTrans();

    return (
        <Card className="gap-0 py-0" data-test={`plan-${plan.key}`}>
            <CardContent className="space-y-5 p-6">
                <div className="flex items-start gap-3">
                    <IconTile icon={BadgeCheck} />
                    <div className="min-w-0 flex-1">
                        <h2 className="truncate text-lg font-medium">
                            {plan.name}
                        </h2>
                        <p className="text-[0.8125rem] text-muted-foreground">
                            {t('admin.plans.clients', {
                                count: plan.clients,
                            })}
                        </p>
                    </div>
                    <div className="-mt-1 -mr-2 shrink-0">
                        <RowActions
                            label={t('backoffice.table.more_actions', {
                                name: plan.name,
                            })}
                            test={`menu-plan-${plan.key}`}
                            edit={(dialog) => (
                                <PlanDialog
                                    modules={modules}
                                    plan={plan}
                                    {...dialog}
                                />
                            )}
                            archive={{
                                url: plansRoutes.archive.url(plan.id),
                                errorKey: 'plan',
                                title: t('admin.plans.archive_title', {
                                    name: plan.name,
                                }),
                                description: t(
                                    'admin.plans.archive_description',
                                ),
                            }}
                        />
                    </div>
                </div>

                <p className="flex flex-wrap items-baseline gap-x-2">
                    <span className="text-2xl font-medium tabular-nums">
                        USD {plan.price}
                    </span>
                    <span className="text-[0.9375rem] text-muted-foreground">
                        {t('admin.price_units.shop')}
                    </span>
                </p>

                <div className="space-y-2">
                    <h3 className="text-[0.9375rem] font-medium">
                        {t('admin.plans.modules')}
                    </h3>
                    <div className="flex flex-wrap gap-1.5">
                        {plan.modules.map((key) => (
                            <Badge key={key} variant="secondary">
                                {t(`admin.modules.${key}`)}
                            </Badge>
                        ))}
                    </div>
                </div>

                <ul className="grid gap-2 text-[0.9375rem] text-muted-foreground sm:grid-cols-3">
                    {(['max_shops', 'max_devices', 'max_staff'] as const).map(
                        (name) => {
                            const Icon = LIMIT_ICONS[name];

                            return (
                                <li
                                    key={name}
                                    className="flex items-center gap-2"
                                >
                                    <Icon className="size-4 shrink-0" />
                                    <span>
                                        {t(`admin.plans.${name}`)}:{' '}
                                        <span className="text-foreground tabular-nums">
                                            {plan[name] ??
                                                t('admin.plans.no_limit')}
                                        </span>
                                    </span>
                                </li>
                            );
                        },
                    )}
                </ul>
            </CardContent>
        </Card>
    );
}

function PlanDialog({
    modules,
    plan,
    open: shown,
    onOpenChange,
}: {
    modules: { key: string }[];
    plan?: Plan;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useDialogState(shown, onOpenChange);
    const limit = (value: number | null | undefined): string =>
        value === null || value === undefined ? '' : String(value);
    const form = useForm({
        name: plan?.name ?? '',
        price: plan?.price ?? '',
        modules: plan?.modules.filter((key) => key !== 'core') ?? [],
        max_shops: limit(plan?.max_shops),
        max_devices: limit(plan?.max_devices),
        max_staff: limit(plan?.max_staff),
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        };

        if (plan) {
            form.put(plansRoutes.update.url(plan.id), options);
        } else {
            form.post(plansRoutes.store.url(), options);
        }
    };

    const limitField = (name: 'max_shops' | 'max_devices' | 'max_staff') => (
        <div className="grid gap-2">
            <Label htmlFor={`${plan?.key ?? 'new'}-${name}`}>
                {t(`admin.plans.${name}`)}
            </Label>
            <Input
                icon={LIMIT_ICONS[name]}
                id={`${plan?.key ?? 'new'}-${name}`}
                type="number"
                min={name === 'max_devices' ? 0 : 1}
                inputMode="numeric"
                placeholder={t('admin.plans.no_limit')}
                value={form.data[name]}
                onChange={(e) => form.setData(name, e.target.value)}
            />
            <InputError message={errors[name]} />
        </div>
    );

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.clearErrors();
            }}
        >
            <DialogContent>
                <form
                    onSubmit={submit}
                    className="-mx-1 max-h-[calc(100dvh-5rem)] space-y-5 overflow-y-auto px-1"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {plan
                                ? t('admin.plans.edit_title', {
                                      name: plan.name,
                                  })
                                : t('admin.plans.add')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('admin.plans.no_limit_hint')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor={`${plan?.key ?? 'new'}-name`}>
                                {t('admin.plans.name')}
                            </Label>
                            <Input
                                icon={BadgeCheck}
                                id={`${plan?.key ?? 'new'}-name`}
                                required
                                maxLength={64}
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                            />
                            <InputError message={errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor={`${plan?.key ?? 'new'}-price`}>
                                {t('admin.plans.price')}
                            </Label>
                            <Input
                                icon={Banknote}
                                id={`${plan?.key ?? 'new'}-price`}
                                required
                                inputMode="decimal"
                                placeholder="10.00"
                                value={form.data.price}
                                onChange={(e) =>
                                    form.setData('price', e.target.value)
                                }
                            />
                            <InputError message={errors.price} />
                        </div>
                    </div>

                    <fieldset className="grid gap-3">
                        <legend className="mb-1 text-sm font-medium">
                            {t('admin.plans.modules')}
                        </legend>
                        <Hint>{t('admin.plans.core_always')}</Hint>
                        {modules.map((module) => (
                            <div
                                key={module.key}
                                className="flex items-center gap-3"
                            >
                                <Checkbox
                                    id={`${plan?.key ?? 'new'}-module-${module.key}`}
                                    checked={form.data.modules.includes(
                                        module.key,
                                    )}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'modules',
                                            checked === true
                                                ? [
                                                      ...form.data.modules,
                                                      module.key,
                                                  ]
                                                : form.data.modules.filter(
                                                      (key) =>
                                                          key !== module.key,
                                                  ),
                                        )
                                    }
                                />
                                <Label
                                    htmlFor={`${plan?.key ?? 'new'}-module-${module.key}`}
                                >
                                    {t(`admin.modules.${module.key}`)}
                                </Label>
                            </div>
                        ))}
                        <InputError
                            message={
                                errors.modules ??
                                Object.entries(errors).find(([key]) =>
                                    key.startsWith('modules.'),
                                )?.[1]
                            }
                        />
                    </fieldset>

                    <div className="grid gap-4 sm:grid-cols-3">
                        {limitField('max_shops')}
                        {limitField('max_devices')}
                        {limitField('max_staff')}
                    </div>

                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('admin.plans.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function AddOnPrice({ addOn }: { addOn: AddOnOption }) {
    const { t } = useTrans();
    const form = useForm({ price: addOn.price ?? '0.00' });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(addOnRoutes.update.url(addOn.key), { preserveScroll: true });
    };

    return (
        <form
            onSubmit={submit}
            className="flex flex-wrap items-end gap-4 py-3"
            data-test={`add-on-${addOn.key}`}
        >
            <div className="grid min-w-40 flex-1 gap-1">
                <span className="font-medium">
                    {t(`admin.modules.${addOn.key}`)}
                </span>
                <span className="text-sm text-muted-foreground">
                    {t(`admin.price_units.${addOn.price_unit ?? 'business'}`)}
                </span>
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`add-on-price-${addOn.key}`}>
                    {t('admin.plans.add_on_price')}
                </Label>
                <Input
                    icon={Banknote}
                    id={`add-on-price-${addOn.key}`}
                    inputMode="decimal"
                    className="w-32"
                    value={form.data.price}
                    onChange={(e) => form.setData('price', e.target.value)}
                />
                <InputError message={form.errors.price} />
            </div>
            <Button
                type="submit"
                variant="outline"
                disabled={form.processing || !form.isDirty}
            >
                {form.processing && <Spinner />}
                {t('admin.plans.save')}
            </Button>
        </form>
    );
}

Plans.layout = {
    breadcrumbs: [{ title: 'admin.plans.title', href: index() }],
};
