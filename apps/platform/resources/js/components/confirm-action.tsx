import { useForm } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';

/**
 * A button that asks before it posts: archive a shop, deactivate a device.
 * A refusal from the server (for example "deactivate its devices first")
 * shows in the dialog. Without a trigger, `open` and `onOpenChange` drive
 * it, for example from an item in a row's "⋮" menu.
 */
export function ConfirmAction({
    url,
    trigger,
    title,
    description,
    confirmLabel,
    errorKey,
    test,
    tone = 'destructive',
    open: shown,
    onOpenChange,
}: {
    url: string;
    trigger?: ReactNode;
    title: string;
    description: string;
    confirmLabel: string;
    /** The validation key the server uses to refuse, e.g. 'shop'. */
    errorKey: string;
    test?: string;
    /** 'default' for an action that undoes, such as restore. */
    tone?: 'destructive' | 'default';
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
    const form = useForm({});
    const errors = form.errors as Record<string, string | undefined>;

    const confirm = (): void => {
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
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
            {trigger && <DialogTrigger asChild>{trigger}</DialogTrigger>}
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <InputError message={errors[errorKey]} />
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="secondary">
                            {t('backoffice.common.cancel')}
                        </Button>
                    </DialogClose>
                    <Button
                        variant={tone}
                        disabled={form.processing}
                        onClick={confirm}
                        data-test={test}
                    >
                        {form.processing && <Spinner />}
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
