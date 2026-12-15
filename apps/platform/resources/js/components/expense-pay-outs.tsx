import { useState } from 'react';
import type { ExpenseCategoryOption } from '@/components/expense-category-select';
import { RecordPayOutDialog } from '@/components/expense-dialogs';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';

type PayOut = {
    id: string;
    at: string;
    currency: string | null;
    amount: string | null;
    reason: string | null;
    note: string | null;
    till: string | null;
    by: string | null;
};

export type PayOuts = { count: number; data: PayOut[] };

/** Cash paid out of a till that may have been a business cost (ADR 0035). */
export function ExpensePayOuts({
    payOuts,
    categories,
}: {
    payOuts: PayOuts;
    categories: ExpenseCategoryOption[];
}) {
    const { t } = useTrans();
    const [recording, setRecording] = useState<PayOut | null>(null);
    const more = payOuts.count - payOuts.data.length;

    return (
        <Card data-test="pay-outs">
            <CardHeader>
                <CardTitle>{t('backoffice.expenses.pay_outs.title')}</CardTitle>
                <CardDescription>
                    {t('backoffice.expenses.pay_outs.description')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <ul className="divide-y divide-border">
                    {payOuts.data.map((payOut) => (
                        <li
                            key={payOut.id}
                            className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0"
                        >
                            <div className="min-w-0">
                                <div className="font-medium break-words">
                                    <span className="tabular-nums">
                                        {payOut.currency} {payOut.amount}
                                    </span>
                                    {' · '}
                                    {payOut.note ??
                                        t(
                                            `backoffice.shifts.reasons.${payOut.reason ?? 'other'}`,
                                        )}
                                </div>
                                <div className="text-[0.8125rem] text-muted-foreground">
                                    {[payOut.at, payOut.till, payOut.by]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                            </div>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setRecording(payOut)}
                                data-test="record-pay-out"
                            >
                                {t('backoffice.expenses.pay_outs.record')}
                            </Button>
                        </li>
                    ))}
                </ul>
                {more > 0 && (
                    <p className="pt-3 text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.expenses.pay_outs.more', {
                            count: more,
                        })}
                    </p>
                )}
            </CardContent>

            {recording !== null && (
                <RecordPayOutDialog
                    key={recording.id}
                    payOut={{
                        id: recording.id,
                        amount: `${recording.currency} ${recording.amount}`,
                    }}
                    categories={categories}
                    onClose={() => setRecording(null)}
                />
            )}
        </Card>
    );
}
