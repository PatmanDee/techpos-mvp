import { Head, useForm } from '@inertiajs/react';
import { Banknote, SquarePen, Percent, Plus, ShieldCheck } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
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
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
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

    return (
        <>
            <Head title={t('backoffice.roles.title')} />

            <div className="space-y-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={t('backoffice.roles.title')}
                        description={t('backoffice.roles.description')}
                    />
                    {canEdit && (
                        <RoleDialog
                            groups={permissionGroups}
                            baseCurrency={baseCurrency}
                            templates={list}
                        />
                    )}
                </div>

                {list
                    .filter((role) => !role.archived)
                    .map((role) => (
                        <Card key={role.id} data-test={`role-${role.name}`}>
                            <CardHeader className="flex flex-row items-start justify-between gap-4">
                                <div className="space-y-1">
                                    <CardTitle className="flex items-center gap-2">
                                        {role.name}
                                        <Badge variant="outline">
                                            {role.system
                                                ? t('backoffice.roles.system')
                                                : t('backoffice.roles.custom')}
                                        </Badge>
                                    </CardTitle>
                                    <CardDescription>
                                        {t('backoffice.roles.members', {
                                            count: role.members,
                                        })}
                                        {' · '}
                                        {t('backoffice.roles.max_discount', {
                                            percent:
                                                role.limits
                                                    .max_discount_percent,
                                        })}
                                        {' · '}
                                        {role.limits.refund_limit === null
                                            ? t(
                                                  'backoffice.roles.no_refund_limit',
                                              )
                                            : t(
                                                  'backoffice.roles.refund_limit',
                                                  {
                                                      amount: `${baseCurrency} ${role.limits.refund_limit}`,
                                                  },
                                              )}
                                    </CardDescription>
                                </div>
                                {canEdit && !role.system && (
                                    <div className="flex gap-2">
                                        <RoleDialog
                                            role={role}
                                            groups={permissionGroups}
                                            baseCurrency={baseCurrency}
                                            templates={list}
                                        />
                                        <ConfirmAction
                                            url={roles.archive.url(role.id)}
                                            errorKey="role"
                                            title={t(
                                                'backoffice.roles.archive_title',
                                                { name: role.name },
                                            )}
                                            description={t(
                                                'backoffice.roles.archive_description',
                                            )}
                                            confirmLabel={t(
                                                'backoffice.common.archive',
                                            )}
                                            trigger={
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                >
                                                    {t(
                                                        'backoffice.common.archive',
                                                    )}
                                                </Button>
                                            }
                                        />
                                    </div>
                                )}
                            </CardHeader>
                            <CardContent>
                                <div className="flex flex-wrap gap-1">
                                    {role.permissions.map((permission) => (
                                        <Badge
                                            key={permission}
                                            variant="secondary"
                                        >
                                            {labels[permission] ?? permission}
                                        </Badge>
                                    ))}
                                </div>
                            </CardContent>
                        </Card>
                    ))}

                {canEdit && (
                    <p className="text-sm text-muted-foreground">
                        {t('backoffice.roles.system_hint')}
                    </p>
                )}
            </div>
        </>
    );
}

function RoleDialog({
    role,
    groups,
    baseCurrency,
    templates,
}: {
    role?: Role;
    groups: PermissionGroup[];
    baseCurrency: string;
    templates: Role[];
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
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
                                className="w-28"
                                value={form.data.max_discount_percent}
                                onChange={(e) =>
                                    form.setData(
                                        'max_discount_percent',
                                        e.target.value,
                                    )
                                }
                            />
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
                                className="w-32"
                                placeholder={t(
                                    'backoffice.roles.no_refund_limit',
                                )}
                                value={form.data.refund_limit}
                                onChange={(e) =>
                                    form.setData('refund_limit', e.target.value)
                                }
                            />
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
