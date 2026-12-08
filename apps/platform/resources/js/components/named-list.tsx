import { useForm } from '@inertiajs/react';
import { SquarePen, Plus, Tag } from 'lucide-react';
import type { ComponentType, FormEvent, ReactNode } from 'react';
import { RowActions } from '@/components/row-actions';
import {
    DataTable,
    EmptyRow,
    InitialsTile,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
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

export type NamedItem = {
    id: string;
    name: string;
    archived: boolean;
    /** Shown next to the name, e.g. "Built in" or "3 products". */
    note?: string | null;
    /** Built-in items that cannot be archived (Retail). */
    locked?: boolean;
};

/**
 * A list of named things the owner adds, renames and archives: categories
 * and price levels (ADR 0017), as a Sneat table. Nothing is deleted. Lists
 * that can grow pass `pagination`.
 */
export function NamedList({
    items,
    pagination,
    storeUrl,
    updateUrl,
    archiveUrl,
    labels,
    errorKey,
    icon = Tag,
}: {
    items: NamedItem[];
    pagination?: Pagination;
    storeUrl: string;
    updateUrl: (id: string) => string;
    archiveUrl: (id: string) => string;
    labels: {
        add: string;
        name: string;
        editTitle: string;
        archived: string;
        archiveTitle: (name: string) => string;
        archiveDescription: string;
        /** The empty state: what the thing is, and a button to add one. */
        none: string;
        noneHint: string;
        /** One line under the dialog title saying what the thing is for. */
        dialogHint?: string;
    };
    icon?: ComponentType<{ className?: string }>;
    errorKey: string;
}) {
    const { t } = useTrans();
    const pageHref = usePageHref();

    return (
        <Card className="gap-0 py-0">
            <div className="flex justify-end px-6 py-4">
                <NameDialog
                    url={storeUrl}
                    title={labels.add}
                    label={labels.name}
                    description={labels.dialogHint}
                />
            </div>

            <DataTable>
                <TableHead>
                    <Th first>{labels.name}</Th>
                    <Th>{t('backoffice.table.status')}</Th>
                    <Th last className="text-right">
                        <span className="sr-only">
                            {t('backoffice.table.actions')}
                        </span>
                    </Th>
                </TableHead>
                <TableBody>
                    {items.length === 0 && (
                        <EmptyRow columns={3}>
                            <EmptyState
                                icon={icon}
                                title={labels.none}
                                description={labels.noneHint}
                                action={
                                    <NameDialog
                                        url={storeUrl}
                                        title={labels.add}
                                        label={labels.name}
                                        description={labels.dialogHint}
                                    />
                                }
                            />
                        </EmptyRow>
                    )}
                    {items.map((item) => (
                        <TableRow key={item.id} data-test="named-item">
                            <Td first>
                                <div className="flex items-center gap-3">
                                    <InitialsTile
                                        id={item.id}
                                        name={item.name}
                                    />
                                    <div className="min-w-0">
                                        <div
                                            className={
                                                item.archived
                                                    ? 'text-muted-foreground line-through'
                                                    : 'font-medium'
                                            }
                                        >
                                            {item.name}
                                        </div>
                                        {item.note && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {item.note}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </Td>
                            <Td>
                                {item.archived ? (
                                    <Badge variant="secondary">
                                        {labels.archived}
                                    </Badge>
                                ) : (
                                    <Badge variant="success">
                                        {t('backoffice.table.active')}
                                    </Badge>
                                )}
                            </Td>
                            <Td last>
                                {!item.archived && (
                                    <div className="flex justify-end">
                                        <RowActions
                                            label={t(
                                                'backoffice.table.more_actions',
                                                { name: item.name },
                                            )}
                                            editLabel={t(
                                                'backoffice.common.rename',
                                            )}
                                            edit={(dialog) => (
                                                <NameDialog
                                                    url={updateUrl(item.id)}
                                                    method="put"
                                                    title={labels.editTitle}
                                                    label={labels.name}
                                                    description={
                                                        labels.dialogHint
                                                    }
                                                    initial={item.name}
                                                    {...dialog}
                                                />
                                            )}
                                            archive={
                                                item.locked
                                                    ? undefined
                                                    : {
                                                          url: archiveUrl(
                                                              item.id,
                                                          ),
                                                          errorKey,
                                                          title: labels.archiveTitle(
                                                              item.name,
                                                          ),
                                                          description:
                                                              labels.archiveDescription,
                                                      }
                                            }
                                        />
                                    </div>
                                )}
                            </Td>
                        </TableRow>
                    ))}
                </TableBody>
            </DataTable>

            {pagination && (
                <TableFooter pagination={pagination} href={pageHref} sizes />
            )}
        </Card>
    );
}

/**
 * A dialog that adds (post) or renames (put) something by its name. A
 * `trigger` replaces the default button.
 */
export function NameDialog({
    url,
    method = 'post',
    title,
    label,
    initial = '',
    description,
    trigger,
    open: shown,
    onOpenChange,
}: {
    url: string;
    method?: 'post' | 'put';
    title: string;
    label: string;
    initial?: string;
    description?: string;
    trigger?: ReactNode;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useDialogState(shown, onOpenChange);
    const form = useForm({ name: initial });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);

                if (method === 'post') {
                    form.reset();
                }
            },
        };

        if (method === 'put') {
            form.put(url, options);
        } else {
            form.post(url, options);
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
                    {trigger ??
                        (method === 'put' ? (
                            <Button variant="ghost" size="sm">
                                <SquarePen />
                                {t('backoffice.common.rename')}
                            </Button>
                        ) : (
                            <Button>
                                <Plus />
                                {title}
                            </Button>
                        ))}
                </DialogTrigger>
            )}
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        {description && (
                            <DialogDescription>{description}</DialogDescription>
                        )}
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`name-${url}`}>{label}</Label>
                        <Input
                            icon={Tag}
                            id={`name-${url}`}
                            required
                            maxLength={64}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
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
