import { useForm } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { ExpenseCategorySelect } from '@/components/expense-category-select';
import type { ExpenseCategoryOption } from '@/components/expense-category-select';
import { ExpenseDuplicateWarning } from '@/components/expense-duplicate-warning';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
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
import { useTrans } from '@/hooks/use-trans';
import expenses from '@/routes/business/expenses';

function FormDialog({
    title,
    body,
    confirm,
    processing,
    destructive = false,
    onClose,
    onSubmit,
    children,
}: {
    title: string;
    body: string;
    confirm: string;
    processing: boolean;
    destructive?: boolean;
    onClose: () => void;
    onSubmit: () => void;
    children: ReactNode;
}) {
    const { t } = useTrans();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form
                    onSubmit={(event: FormEvent) => {
                        event.preventDefault();
                        onSubmit();
                    }}
                    className="space-y-6"
                >
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>{body}</DialogDescription>
                    </DialogHeader>
                    {children}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('backoffice.expenses.form.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            variant={destructive ? 'destructive' : 'default'}
                            disabled={processing}
                            data-test="confirm-expense-dialog"
                        >
                            {processing && <Spinner />}
                            {confirm}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * ADR 0035: record a till pay-out as an expense, once. Mounted only while
 * it is open, so each pay-out starts with a clean form.
 */
export function RecordPayOutDialog({
    payOut,
    categories,
    onClose,
}: {
    payOut: { id: string; amount: string };
    categories: ExpenseCategoryOption[];
    onClose: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({ category: '' });
    // `duplicate` is an answer about the whole form, not a field of it.
    const duplicate = (form.errors as Record<string, string | undefined>)
        .duplicate;

    const submit = (): void => {
        form.transform((data) => ({
            ...data,
            confirmed: duplicate !== undefined,
        }));
        form.post(expenses.payOut.url(payOut.id), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <FormDialog
            title={t('backoffice.expenses.pay_outs.dialog_title', {
                amount: payOut.amount,
            })}
            body={t('backoffice.expenses.pay_outs.dialog_body')}
            confirm={t(
                duplicate === undefined
                    ? 'backoffice.expenses.form.save'
                    : 'backoffice.expenses.form.save_anyway',
            )}
            processing={form.processing}
            onClose={onClose}
            onSubmit={submit}
        >
            <div className="grid gap-2">
                <Label htmlFor="pay-out-category">
                    {t('backoffice.expenses.form.category')}
                </Label>
                <ExpenseCategorySelect
                    id="pay-out-category"
                    value={form.data.category}
                    categories={categories}
                    invalid={form.errors.category !== undefined}
                    onChange={(value) => form.setData('category', value)}
                />
                <InputError message={form.errors.category} />
            </div>
            <ExpenseDuplicateWarning message={duplicate} />
        </FormDialog>
    );
}

/** ADR 0035: undo an expense with a reversing row. A reason is required. */
export function ReverseExpenseDialog({
    expense,
    onClose,
}: {
    expense: { id: string; amount: string; category: string };
    onClose: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({ reason: '' });

    return (
        <FormDialog
            title={t('backoffice.expenses.reverse.title')}
            body={t('backoffice.expenses.reverse.body', {
                amount: expense.amount,
                category: expense.category.toLowerCase(),
            })}
            confirm={t('backoffice.expenses.reverse.confirm')}
            processing={form.processing}
            destructive
            onClose={onClose}
            onSubmit={() =>
                form.post(expenses.reverse.url(expense.id), {
                    preserveScroll: true,
                    onSuccess: onClose,
                })
            }
        >
            <div className="grid gap-2">
                <Label htmlFor="reverse-reason">
                    {t('backoffice.expenses.reverse.reason')}
                </Label>
                <Input
                    id="reverse-reason"
                    autoComplete="off"
                    maxLength={255}
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    aria-invalid={form.errors.reason !== undefined}
                />
                <InputError message={form.errors.reason} />
            </div>
        </FormDialog>
    );
}
