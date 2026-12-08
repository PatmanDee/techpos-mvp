import { Head, useForm } from '@inertiajs/react';
import {
    Banknote,
    Check,
    Percent,
    Plus,
    ShieldCheck,
    SquarePen,
    Users,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { IconTile } from '@/components/data-table';
import { RowActions } from '@/components/row-actions';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useDialogState } from '@/hooks/use-dialog-state';
import { useTrans } from '@/hooks/use-trans';
import roles, { index } from '@/routes/business/roles';

type Role = {
    id: string;
    name: string;
    system: boolean;
    permissions: string[];
    limits: {
        max_discount_percent: string;
        /** Decimal string in the base currency; null means no limit. */
        refund_limit: string | null;
    };
    members: number;
    archived: boolean;
};

type PermissionGroup = {
    key: string;
    label: string;
    permissions: { value: string; label: string; owner_only: boolean }[];
};

type Props = {
    roles: Role[];
    permissionGroups: PermissionGroup[];
    baseCurrency: string;
    canEdit: boolean;
};

/** A limit of "0", "0.00" and so on: nothing may be given. Text only, no arithmetic. */
const isZero = (value: string): boolean => /^0+(\.0+)?$/.test(value);

export default function Roles({
    roles: list,
    permissionGroups,
    baseCurrency,
    canEdit,
}: Props) {
    const { t } = useTrans();
    const labels = Object.fromEntries(
        permissionGroups.flatMap((group) =>
            group.permissions.map((p) => [p.value, p.label]),
        ),
    );

    const [adding, setAdding] = useState(false);
    const active = list.filter((role) => !role.archived);

    return (
        <>
            <Head title={t('backoffice.roles.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.roles.title')}
                    description={t('backoffice.roles.description')}
                    hint={
                        canEdit ? t('backoffice.roles.system_hint') : undefined
                    }
                />

                <div className="grid items-start gap-6 md:grid-cols-2 xl:grid-cols-3">
                    {active.map((role) => (
                        <Card
                            key={role.id}
                            className="gap-0 py-0"
                            data-test={`role-${role.name}`}
                        >
                            <CardContent className="space-y-5 p-6">
                                <div className="flex items-start gap-3">
                                    <IconTile
                                        icon={ShieldCheck}
                                        tone={
                                            role.system
                                                ? 'bg-primary/16 text-primary'
                                                : 'bg-info/16 text-info'
                                        }
                                    />
                                    <div className="min-w-0 flex-1">
                                        <h2 className="truncate text-lg font-medium">
                                            {role.name}
                                        </h2>
                                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                            <Badge variant="secondary">
                                                {role.system
                                                    ? t(
                                                          'backoffice.roles.system',
                                                      )
                                                    : t(
                                                          'backoffice.roles.custom',
                                                      )}
                                            </Badge>
                                            <span className="flex items-center gap-1 text-[0.8125rem] text-muted-foreground">
                                                <Users className="size-3.5" />
                                                {t('backoffice.roles.members', {
                                                    count: role.members,
                                                })}
                                            </span>
                                        </div>
                                    </div>
                                    {canEdit && !role.system && (
                                        <div className="-mt-1 -mr-2 shrink-0">
                                            <RowActions
                                                label={t(
                                                    'backoffice.table.more_actions',
                                                    { name: role.name },
                                                )}
                                                edit={(dialog) => (
                                                    <RoleDialog
                                                        role={role}
                                                        groups={
                                                            permissionGroups
                                                        }
                                                        baseCurrency={
                                                            baseCurrency
                                                        }
                                                        templates={list}
                                                        {...dialog}
                                                    />
                                                )}
                                                archive={{
                                                    url: roles.archive.url(
                                                        role.id,
                                                    ),
                                                    errorKey: 'role',
                                                    title: t(
                                                        'backoffice.roles.archive_title',
                                                        { name: role.name },
                                                    ),
                                                    description: t(
                                                        'backoffice.roles.archive_description',
                                                    ),
                                                }}
                                            />
                                        </div>
                                    )}
                                </div>

                                <dl className="grid grid-cols-2 gap-3 text-[0.9375rem]">
                                    <div className="rounded-md bg-muted/60 px-3 py-2">
                                        <dt className="text-[0.8125rem] text-muted-foreground">
                                            {t('backoffice.roles.discounts')}
                                        </dt>
                                        <dd className="font-medium tabular-nums">
                                            {isZero(
                                                role.limits
                                                    .max_discount_percent,
                                            )
                                                ? t('backoffice.roles.none')
                                                : t('backoffice.roles.up_to', {
                                                      value: `${role.limits.max_discount_percent}%`,
                                                  })}
                                        </dd>
                                    </div>
                                    <div className="rounded-md bg-muted/60 px-3 py-2">
                                        <dt className="text-[0.8125rem] text-muted-foreground">
                                            {t('backoffice.roles.refunds')}
                                        </dt>
                                        <dd className="font-medium tabular-nums">
                                            {role.limits.refund_limit === null
                                                ? t('backoffice.roles.no_limit')
                                                : isZero(
                                                        role.limits
                                                            .refund_limit,
                                                    )
                                                  ? t('backoffice.roles.none')
                                                  : t(
                                                        'backoffice.roles.up_to',
                                                        {
                                                            value: `${baseCurrency} ${role.limits.refund_limit}`,
                                                        },
                                                    )}
                                        </dd>
                                    </div>
                                </dl>

                                <div className="space-y-2">
                                    <h3 className="text-[0.9375rem] font-medium">
                                        {t('backoffice.roles.may')}
                                    </h3>
                                    <ul className="space-y-1.5 text-[0.875rem] text-muted-foreground">
                                        {role.permissions.map((permission) => (
                                            <li
                                                key={permission}
                                                className="flex items-start gap-2"
                                            >
                                                <Check className="mt-0.5 size-3.5 shrink-0 text-success" />
                                                {labels[permission] ??
                                                    permission}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </CardContent>
                        </Card>
                    ))}

                    {canEdit && (
                        <>
                            <button
                                type="button"
                                onClick={() => setAdding(true)}
                                className="flex min-h-56 flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 text-center text-muted-foreground transition-colors hover:border-primary hover:text-primary focus-visible:border-primary focus-visible:outline-none"
                                data-test="add-role"
                            >
                                <span className="flex size-11 items-center justify-center rounded-md bg-primary/16 text-primary">
                                    <Plus className="size-6" />
                                </span>
                                <span className="font-medium">
                                    {t('backoffice.roles.add')}
                                </span>
                                <span className="text-[0.8125rem]">
                                    {t('backoffice.roles.add_hint')}
                                </span>
                            </button>
                            <RoleDialog
                                groups={permissionGroups}
                                baseCurrency={baseCurrency}
                                templates={list}
                                open={adding}
                                onOpenChange={setAdding}
                            />
                        </>
                    )}
                </div>
            </div>
        </>
    );
}

function RoleDialog({
    role,
    groups,
    baseCurrency,
    templates,
    open: shown,
    onOpenChange,
}: {
    role?: Role;
    groups: PermissionGroup[];
    baseCurrency: string;
    templates: Role[];
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useDialogState(shown, onOpenChange);
    const form = useForm({
        name: role?.name ?? '',
        permissions: role?.permissions ?? ['sales.sell'],
        max_discount_percent: role?.limits.max_discount_percent ?? '0',
        refund_limit: role?.limits.refund_limit ?? '0.00',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const permissionError = Object.entries(errors).find(([key]) =>
        key.startsWith('permissions'),
    )?.[1];

    const toggle = (value: string, on: boolean): void => {
        form.setData(
            'permissions',
            on
                ? [...form.data.permissions, value]
                : form.data.permissions.filter((p) => p !== value),
        );
    };

    const startFrom = (template: Role): void => {
        form.setData((data) => ({
            ...data,
            permissions: template.permissions.filter(
                (p) => p !== 'billing.manage',
            ),
            max_discount_percent: template.limits.max_discount_percent,
            refund_limit: template.limits.refund_limit ?? '',
        }));
    };

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            refund_limit: data.refund_limit === '' ? null : data.refund_limit,
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);

                if (!role) {
                    form.reset();
                }
            },
        };

        if (role) {
            form.put(roles.update.url(role.id), options);
        } else {
            form.post(roles.store.url(), options);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.clearErrors();
            }}
        >
            {shown === undefined && (
                <DialogTrigger asChild>
                    {role ? (
                        <Button variant="ghost" size="sm">
                            <SquarePen />
                            {t('backoffice.common.edit')}
                        </Button>
                    ) : (
                        <Button data-test="add-role">
                            <Plus />
                            {t('backoffice.roles.add')}
                        </Button>
                    )}
                </DialogTrigger>
            )}
            <DialogContent className="sm:max-w-2xl">
                {/* The form scrolls, not the dialog, so the corner close button is not clipped. */}
                <form
                    onSubmit={submit}
                    className="-mx-2 max-h-[calc(90svh-5rem)] space-y-6 overflow-y-auto px-2"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {role
                                ? t('backoffice.roles.edit_title', {
                                      name: role.name,
                                  })
                                : t('backoffice.roles.add')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.roles.form_hint')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="role-name">
                            {t('backoffice.roles.name')}
                        </Label>
                        <Input
                            icon={ShieldCheck}
                            id="role-name"
                            required
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={errors.name} />
                    </div>

                    {!role && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <span className="text-muted-foreground">
                                {t('backoffice.roles.start_from')}
                            </span>
                            {templates
                                .filter((r) => r.system && !r.archived)
                                .map((template) => (
                                    <Button
                                        key={template.id}
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => startFrom(template)}
                                    >
                                        {template.name}
                                    </Button>
                                ))}
                        </div>
                    )}

                    {groups.map((group) => (
                        <fieldset key={group.key} className="space-y-2">
                            <legend className="mb-2 text-sm font-medium">
                                {group.label}
                            </legend>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {group.permissions
                                    .filter((p) => !p.owner_only)
                                    .map((p) => (
                                        <div
                                            key={p.value}
                                            className="flex items-center gap-2"
                                        >
                                            <Checkbox
                                                id={`perm-${p.value}`}
                                                checked={form.data.permissions.includes(
                                                    p.value,
                                                )}
                                                onCheckedChange={(checked) =>
                                                    toggle(
                                                        p.value,
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor={`perm-${p.value}`}
                                                className="font-normal"
                                            >
                                                {p.label}
                                            </Label>
                                        </div>
                                    ))}
                            </div>
                        </fieldset>
                    ))}
                    <InputError message={permissionError} />

                    <div className="grid gap-6 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="role-discount">
                                {t('backoffice.roles.max_discount_label')}
                            </Label>
                            <Input
                                icon={Percent}
                                id="role-discount"
                                inputMode="decimal"
                                value={form.data.max_discount_percent}
                                onChange={(e) =>
                                    form.setData(
                                        'max_discount_percent',
                                        e.target.value,
                                    )
                                }
                            />
                            <Hint>{t('backoffice.roles.discount_hint')}</Hint>
                            <InputError message={errors.max_discount_percent} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="role-refund">
                                {t('backoffice.roles.refund_limit_label', {
                                    currency: baseCurrency,
                                })}
                            </Label>
                            <Input
                                icon={Banknote}
                                id="role-refund"
                                inputMode="decimal"
                                placeholder={t(
                                    'backoffice.roles.no_refund_limit',
                                )}
                                value={form.data.refund_limit}
                                onChange={(e) =>
                                    form.setData('refund_limit', e.target.value)
                                }
                            />
                            <Hint>{t('backoffice.roles.refund_hint')}</Hint>
                            <InputError message={errors.refund_limit} />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('backoffice.common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Roles.layout = {
    breadcrumbs: [{ title: 'backoffice.roles.title', href: index() }],
};
