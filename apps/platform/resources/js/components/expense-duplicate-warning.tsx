import { TriangleAlert } from 'lucide-react';
import { useTrans } from '@/hooks/use-trans';

/**
 * ADR 0035: the same amount was recorded within a day of this one. It is a
 * warning, not a refusal: the form's button then says "Save it anyway".
 */
export function ExpenseDuplicateWarning({ message }: { message?: string }) {
    const { t } = useTrans();

    if (message === undefined) {
        return null;
    }

    return (
        <div
            role="alert"
            className="flex items-start gap-3 rounded-md border border-warning/40 bg-warning/10 px-4 py-3 text-[0.9375rem]"
            data-test="expense-duplicate"
        >
            <TriangleAlert
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-warning"
            />
            <div>
                <p className="font-medium">
                    {t('backoffice.expenses.form.duplicate_title')}
                </p>
                <p>{message}</p>
            </div>
        </div>
    );
}
