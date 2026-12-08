import { useForm } from '@inertiajs/react';
import { Pencil, Plus, Tag } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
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
 * and price levels (ADR 0017). Nothing is deleted.
 */
export function NamedList({
    items,
    storeUrl,
    updateUrl,
    archiveUrl,
    labels,
    errorKey,
}: {
    items: NamedItem[];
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
        none: string;
    };
    errorKey: string;
}) {
    const { t } = useTrans();

    return (
        <div className="space-y-4">
            <div className="flex justify-end">
                <NameDialog
                    url={storeUrl}
                    title={labels.add}
                    label={labels.name}
                />
            </div>

            {items.length === 0 ? (
                <p className="rounded-lg bg-card p-6 text-[0.9375rem] text-muted-foreground shadow-card">
                    {labels.none}
                </p>
            ) : (
                <ul className="divide-y rounded-lg bg-card shadow-card">
                    {items.map((item) => (
                        <li
                            key={item.id}
                            className="flex flex-wrap items-center justify-between gap-3 px-6 py-4"
                            data-test="named-item"
                        >
                            <div className="flex items-center gap-2">
                                <span
                                    className={
                                        item.archived
                                            ? 'text-muted-foreground line-through'
                                            : 'font-medium'
                                    }
                                >
                                    {item.name}
                                </span>
                                {item.note && (
                                    <span className="text-sm text-muted-foreground">
                                        {item.note}
                                    </span>
                                )}
                                {item.archived && (
                                    <Badge variant="outline">
                                        {labels.archived}
                                    </Badge>
                                )}
                            </div>
                            {!item.archived && (
                                <div className="flex gap-2">
                                    <NameDialog
                                        url={updateUrl(item.id)}
                                        method="put"
                                        title={labels.editTitle}
                                        label={labels.name}
                                        initial={item.name}
                                    />
                                    {!item.locked && (
                                        <ConfirmAction
                                            url={archiveUrl(item.id)}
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
                                            title={labels.archiveTitle(
                                                item.name,
                                            )}
                                            description={
                                                labels.archiveDescription
                                            }
                                            confirmLabel={t(
                                                'backoffice.common.archive',
                                            )}
                                            errorKey={errorKey}
                                        />
                                    )}
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function NameDialog({
    url,
    method = 'post',
    title,
    label,
    initial = '',
}: {
    url: string;
    method?: 'post' | 'put';
    title: string;
    label: string;
    initial?: string;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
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
            <DialogTrigger asChild>
                {method === 'put' ? (
                    <Button variant="ghost" size="sm">
                        <Pencil />
                        {t('backoffice.common.rename')}
                    </Button>
                ) : (
                    <Button>
                        <Plus />
                        {title}
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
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
