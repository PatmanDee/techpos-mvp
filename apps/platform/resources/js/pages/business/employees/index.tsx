import { Head, useForm } from '@inertiajs/react';
import { KeyRound, Plus, Smartphone, User } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { PinField } from '@/components/pin-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import employees, { index } from '@/routes/business/employees';

type Employee = {
    id: string;
    name: string;
    phone: string | null;
    role_id: string;
    role: string;
    is_owner: boolean;
    has_pin: boolean;
    pin_set_at: string | null;
    active: boolean;
    is_you: boolean;
    can_manage: boolean;
};

type RoleOption = { id: string; name: string; key?: string | null };

export default function Employees({
    employees: list,
    roles,
}: {
    employees: Employee[];
    roles: RoleOption[];
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.employees.title')} />

            <div className="space-y-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={t('backoffice.employees.title')}
                        description={t('backoffice.employees.description')}
                    />
                    <AddEmployeeDialog roles={roles} />
                </div>

                <div className="divide-y rounded-lg bg-card shadow-card">
                    {list.map((employee) => (
                        <EmployeeRow
                            key={employee.id}
                            employee={employee}
                            roles={roles}
                        />
                    ))}
                </div>
            </div>
        </>
    );
}

function EmployeeRow({
    employee,
    roles,
}: {
    employee: Employee;
    roles: RoleOption[];
}) {
    const { t } = useTrans();
    const form = useForm({ role_id: employee.role_id });
    const errors = form.errors as Record<string, string | undefined>;
    const editable = employee.active && employee.can_manage;
    // A role the person may not give (Owner, for a manager) is still shown.
    const options = roles.some((role) => role.id === employee.role_id)
        ? roles
        : [{ id: employee.role_id, name: employee.role }, ...roles];

    const changeRole = (roleId: string): void => {
        form.transform(() => ({ role_id: roleId }));
        form.put(employees.update.url(employee.id), {
            preserveScroll: true,
            onError: () => form.setData('role_id', employee.role_id),
        });
        form.setData('role_id', roleId);
    };

    return (
        <div
            className="flex flex-wrap items-center gap-x-6 gap-y-3 px-6 py-4"
            data-test={`employee-${employee.phone ?? employee.id}`}
        >
            <div className="min-w-48 flex-1">
                <div className="font-medium">
                    {employee.name}
                    {employee.is_you && (
                        <span className="ml-2 text-sm text-muted-foreground">
                            {t('backoffice.employees.you')}
                        </span>
                    )}
                </div>
                <div className="text-sm text-muted-foreground">
                    {employee.phone ?? t('backoffice.employees.pin_only')}
                </div>
            </div>

            <div className="w-44">
                {editable && !employee.is_you ? (
                    <Select
                        value={form.data.role_id}
                        onValueChange={changeRole}
                        disabled={form.processing}
                    >
                        <SelectTrigger
                            aria-label={t('backoffice.employees.role')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {options.map((role) => (
                                <SelectItem key={role.id} value={role.id}>
                                    {role.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                ) : (
                    <span className="text-sm">{employee.role}</span>
                )}
                <InputError message={errors.role_id ?? errors.employee} />
            </div>

            <div className="w-28">
                {!employee.active ? (
                    <Badge variant="outline">
                        {t('backoffice.employees.deactivated')}
                    </Badge>
                ) : employee.has_pin ? (
                    <Badge variant="secondary">
                        {t('backoffice.employees.pin_set')}
                    </Badge>
                ) : (
                    <Badge variant="destructive">
                        {t('backoffice.employees.no_pin')}
                    </Badge>
                )}
            </div>

            <div className="flex gap-1">
                {editable && <PinDialog employee={employee} />}
                {editable && !employee.is_you && (
                    <ConfirmAction
                        url={employees.deactivate.url(employee.id)}
                        errorKey="employee"
                        title={t('backoffice.employees.deactivate_title', {
                            name: employee.name,
                        })}
                        description={t(
                            'backoffice.employees.deactivate_description',
                        )}
                        confirmLabel={t('backoffice.employees.deactivate')}
                        trigger={
                            <Button variant="ghost" size="sm">
                                {t('backoffice.employees.deactivate')}
                            </Button>
                        }
                    />
                )}
            </div>
        </div>
    );
}

function PinDialog({ employee }: { employee: Employee }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ pin: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(employees.pin.url(employee.id), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <KeyRound />
                    {employee.has_pin
                        ? t('backoffice.employees.reset_pin')
                        : t('backoffice.employees.set_pin')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.employees.pin_title', {
                                name: employee.name,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.employees.pin_hint')}
                        </DialogDescription>
                    </DialogHeader>
                    <PinField
                        id={`pin-${employee.id}`}
                        autoFocus
                        value={form.data.pin}
                        onChange={(pin) => form.setData('pin', pin)}
                        error={errors.pin ?? errors.employee}
                    />
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={
                                form.processing || form.data.pin.length !== 4
                            }
                        >
                            {form.processing && <Spinner />}
                            {t('backoffice.employees.save_pin')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function AddEmployeeDialog({ roles }: { roles: RoleOption[] }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const cashier = roles.find((role) => role.key === 'cashier') ?? roles[0];
    const form = useForm({
        name: '',
        phone: '',
        role_id: cashier?.id ?? '',
        pin: '',
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        // The PIN is optional here; it can be set later from the list.
        form.transform((data) => ({ ...data, pin: data.pin || null }));
        form.post(employees.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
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
                <Button data-test="add-employee">
                    <Plus />
                    {t('backoffice.employees.add')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.employees.add')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.employees.add_hint')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="employee-name">
                            {t('backoffice.employees.name')}
                        </Label>
                        <Input
                            icon={User}
                            id="employee-name"
                            required
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="employee-phone">
                            {t('backoffice.employees.phone_optional')}
                        </Label>
                        <Input
                            icon={Smartphone}
                            id="employee-phone"
                            type="tel"
                            placeholder="0772 123 456"
                            value={form.data.phone}
                            onChange={(e) =>
                                form.setData('phone', e.target.value)
                            }
                        />
                        <InputError message={form.errors.phone} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="employee-role">
                            {t('backoffice.employees.role')}
                        </Label>
                        <Select
                            value={form.data.role_id}
                            onValueChange={(value) =>
                                form.setData('role_id', value)
                            }
                        >
                            <SelectTrigger id="employee-role" className="w-60">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {roles.map((role) => (
                                    <SelectItem key={role.id} value={role.id}>
                                        {role.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.role_id} />
                    </div>
                    <PinField
                        id="employee-pin"
                        value={form.data.pin}
                        onChange={(pin) => form.setData('pin', pin)}
                        error={form.errors.pin}
                    />
                    {/* The plan's staff limit (ADR 0016). */}
                    <InputError
                        message={
                            (form.errors as Record<string, string | undefined>)
                                .limit
                        }
                    />
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                (form.data.pin.length > 0 &&
                                    form.data.pin.length !== 4)
                            }
                        >
                            {form.processing && <Spinner />}
                            {t('backoffice.employees.add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Employees.layout = {
    breadcrumbs: [{ title: 'backoffice.employees.title', href: index() }],
};
