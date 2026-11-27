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
 * shows in the dialog.
 */
export function ConfirmAction({
    url,
    trigger,
    title,
    description,
    confirmLabel,
    errorKey,
    test,
}: {
    url: string;
    trigger: ReactNode;
    title: string;
    description: string;
    confirmLabel: string;
    /** The validation key the server uses to refuse, e.g. 'shop'. */
    errorKey: string;
    test?: string;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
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
            <DialogTrigger asChild>{trigger}</DialogTrigger>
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
                        variant="destructive"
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
