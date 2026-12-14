import { Head, router, useForm } from '@inertiajs/react';
import { ArchiveRestore, Plus, SquarePen, Tag } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { InitialsTile } from '@/components/data-table';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { RowActions } from '@/components/row-actions';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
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
import { cn } from '@/lib/utils';
import groupRoutes, { index } from '@/routes/business/customer-groups';

type Group = {
    id: string;
    name: string;
    price_level_id: string | null;
    level: string | null;
    customers: number;
    archived: boolean;
};

type Level = { id: string; name: string };

const RETAIL = 'retail';

/**
 * CUS-04, ADR 0031, ADR 0024: customer groups, a card each like the price
 * levels page: the level the group buys at and how many customers are in
 * it, with edit and archive (or restore). Customers with their own level
 * keep it.
 */
export default function CustomerGroups({
    groups,
    levels,
}: {
    groups: Group[];
    levels: Level[];
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.customer_groups.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.customer_groups.title')}
                    description={t('backoffice.customer_groups.description')}
                />

                <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                    {groups.map((group) => (
                        <GroupCard
                            key={group.id}
                            group={group}
                            levels={levels}
                        />
                    ))}

                    <GroupDialog
                        levels={levels}
                        trigger={
                            <button
                                type="button"
                                className="flex min-h-40 flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 text-center text-muted-foreground transition-colors hover:border-primary hover:text-primary focus-visible:border-primary focus-visible:outline-none"
                                data-test="add-group"
                            >
                                <span className="flex size-11 items-center justify-center rounded-md bg-primary/16 text-primary">
                                    <Plus className="size-6" />
                                </span>
                                <span className="font-medium">
                                    {t('backoffice.customer_groups.add')}
                                </span>
                                {groups.length === 0 && (
                                    <span className="text-[0.8125rem]">
                                        {t(
                                            'backoffice.customer_groups.none_hint',
                                        )}
                                    </span>
                                )}
                            </button>
                        }
                    />
                </div>
            </div>
        </>
    );
}

function GroupCard({ group, levels }: { group: Group; levels: Level[] }) {
    const { t } = useTrans();

    return (
        <Card
            className={cn('gap-0 py-0', group.archived && 'opacity-70')}
            data-test={`group-${group.name}`}
        >
            <CardContent className="flex h-full flex-col gap-4 p-6">
                <div className="flex items-start gap-3">
                    <InitialsTile id={group.id} name={group.name} />
                    <div className="min-w-0 flex-1">
                        <h2 className="truncate text-lg font-medium">
                            {group.name}
                        </h2>
                        {group.archived && (
                            <Badge variant="secondary" className="mt-1">
                                {t('backoffice.customer_groups.archived')}
                            </Badge>
                        )}
                    </div>
                    <div className="-mt-1 -mr-2 shrink-0">
                        <RowActions
                            label={t('backoffice.table.more_actions', {
                                name: group.name,
                            })}
                            test={`menu-group-${group.name}`}
                            edit={
                                group.archived
                                    ? undefined
                                    : (dialog) => (
                                          <GroupDialog
                                              group={group}
                                              levels={levels}
                                              {...dialog}
                                          />
                                      )
                            }
                            archive={
                                group.archived
                                    ? undefined
                                    : {
                                          url: groupRoutes.archive.url(
                                              group.id,
                                          ),
                                          errorKey: 'group',
                                          title: t(
                                              'backoffice.customer_groups.archive_title',
                                              { name: group.name },
                                          ),
                                          description: t(
                                              'backoffice.customer_groups.archive_description',
                                          ),
                                      }
                            }
                        >
                            {group.archived && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        router.post(
                                            groupRoutes.restore.url(group.id),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <ArchiveRestore />
                                    {t('backoffice.customer_groups.restore')}
                                </DropdownMenuItem>
                            )}
                        </RowActions>
                    </div>
                </div>

                <dl className="grid gap-1 text-[0.9375rem]">
                    <div className="flex justify-between gap-2">
                        <dt className="text-muted-foreground">
                            {t('backoffice.customer_groups.level')}
                        </dt>
                        <dd>
                            {group.level ??
                                t('backoffice.customer_groups.retail')}
                        </dd>
                    </div>
                    <div className="flex justify-between gap-2">
                        <dt className="sr-only">
                            {t('backoffice.customers.title')}
                        </dt>
                        <dd className="text-muted-foreground">
                            {t('backoffice.customer_groups.customers', {
                                count: group.customers,
                            })}
                        </dd>
                    </div>
                </dl>
            </CardContent>
        </Card>
    );
}

function GroupDialog({
    group,
    levels,
    trigger,
    open: shown,
    onOpenChange,
}: {
    group?: Group;
    levels: Level[];
    trigger?: ReactNode;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const [own, setOwn] = useState(false);
    const open = shown ?? own;
    const setOpen = (next: boolean): void => {
        setOwn(next);
        onOpenChange?.(next);
    };
    const form = useForm({
        name: group?.name ?? '',
        price_level_id: group?.price_level_id ?? (null as string | null),
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);

                if (group === undefined) {
                    form.reset();
                }
            },
        };

        if (group) {
            form.put(groupRoutes.update.url(group.id), options);
        } else {
            form.post(groupRoutes.store.url(), options);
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
                    {trigger ?? (
                        <Button variant="ghost" size="sm">
                            <SquarePen />
                            {t('backoffice.customer_groups.edit')}
                        </Button>
                    )}
                </DialogTrigger>
            )}
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {group
                                ? t('backoffice.customer_groups.edit')
                                : t('backoffice.customer_groups.add')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="group-name">
                            {t('backoffice.customer_groups.name')}
                        </Label>
                        <Input
                            icon={Tag}
                            id="group-name"
                            required
                            maxLength={60}
                            placeholder={t(
                                'backoffice.customer_groups.name_placeholder',
                            )}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            aria-invalid={form.errors.name !== undefined}
                            data-test="group-name"
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="group-level">
                            {t('backoffice.customer_groups.level')}
                        </Label>
                        <Select
                            value={form.data.price_level_id ?? RETAIL}
                            onValueChange={(value) =>
                                form.setData(
                                    'price_level_id',
                                    value === RETAIL ? null : value,
                                )
                            }
                        >
                            <SelectTrigger
                                id="group-level"
                                className="w-full"
                                data-test="group-level"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={RETAIL}>
                                    {t('backoffice.customer_groups.retail')}
                                </SelectItem>
                                {levels.map((level) => (
                                    <SelectItem key={level.id} value={level.id}>
                                        {level.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Hint>
                            {t('backoffice.customer_groups.level_hint')}
                        </Hint>
                        <InputError message={form.errors.price_level_id} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('backoffice.customer_groups.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

CustomerGroups.layout = {
    breadcrumbs: [{ title: 'backoffice.customer_groups.title', href: index() }],
};
