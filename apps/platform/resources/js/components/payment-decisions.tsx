import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import checks from '@/routes/business/payment-checks';

/** One electronic payment, as the Payment checks pages receive it (ADR 0036). */
export type Payment = {
    id: string;
    at: string;
    shop: string | null;
    by: string | null;
    receipt: string | null;
    method: string;
    reference: string | null;
    currency: string;
    amount: string;
    result: 'unverified' | 'accepted' | 'not_received';
    /** The decision in force; undoing names it. */
    check: string | null;
    voided: boolean;
    reused: boolean;
    decided_by: string | null;
    reason: string | null;
    /** Taken by the person looking, who is not an owner. */
    own: boolean;
};

type Decision = 'accept' | 'not_received' | 'undo';

const TONES = {
    unverified: 'warning',
    accepted: 'success',
    not_received: 'destructive',
} as const;

/** The result, and what else a person should know about the payment. */
export function PaymentBadges({ payment }: { payment: Payment }) {
    const { t } = useTrans();

    return (
        <div className="flex flex-wrap gap-1.5">
            <Badge variant={TONES[payment.result]} data-test="payment-result">
                {t(`backoffice.payment_checks.results.${payment.result}`)}
            </Badge>
            {payment.reused && (
                <Badge variant="warning">
                    {t('backoffice.payment_checks.reused')}
                </Badge>
            )}
            {payment.voided && (
                <Badge variant="secondary">
                    {t('backoffice.payment_checks.voided')}
                </Badge>
            )}
        </div>
    );
}

/**
 * PAY-10, ADR 0036: accept a payment, mark it not received, or undo either.
 * Nobody but an owner may accept or undo on a payment they took themselves;
 * the server checks that again.
 */
export function PaymentActions({ payment }: { payment: Payment }) {
    const { t } = useTrans();
    const [deciding, setDeciding] = useState<Decision | null>(null);
    const undecided = payment.result === 'unverified';
    const offered: Decision[] = [
        ...(undecided && !payment.own ? (['accept'] as const) : []),
        ...(undecided ? (['not_received'] as const) : []),
        ...(!undecided && !payment.own ? (['undo'] as const) : []),
    ];

    return (
        <>
            {offered.map((decision) => (
                <Button
                    key={decision}
                    variant="outline"
                    size="sm"
                    onClick={() => setDeciding(decision)}
                    data-test={`payment-${decision}`}
                >
                    {t(`backoffice.payment_checks.${decision}.button`)}
                </Button>
            ))}
            {deciding !== null && (
                <DecisionDialog
                    payment={payment}
                    decision={deciding}
                    onClose={() => setDeciding(null)}
                />
            )}
        </>
    );
}

/** Mounted only while it is open, so each payment starts with a clean form. */
function DecisionDialog({
    payment,
    decision,
    onClose,
}: {
    payment: Payment;
    decision: Decision;
    onClose: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({
        reason:
            decision === 'accept'
                ? t('backoffice.payment_checks.accept.reason_default')
                : '',
        check: payment.check,
    });
    const url = {
        accept: checks.accept.url(payment.id),
        not_received: checks.notReceived.url(payment.id),
        undo: checks.undo.url(payment.id),
    }[decision];
    const words = {
        amount: `${payment.currency} ${payment.amount}`,
        reference:
            payment.reference ?? t('backoffice.payment_checks.no_reference'),
    };

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(url, { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t(`backoffice.payment_checks.${decision}.title`)}
                        </DialogTitle>
                        <DialogDescription className="break-words">
                            {t(
                                `backoffice.payment_checks.${decision}.body`,
                                words,
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="payment-reason">
                            {t(`backoffice.payment_checks.${decision}.reason`)}
                        </Label>
                        <Input
                            id="payment-reason"
                            autoComplete="off"
                            maxLength={255}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                            aria-invalid={form.errors.reason !== undefined}
                        />
                        <InputError
                            message={form.errors.reason ?? form.errors.check}
                        />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('backoffice.payment_checks.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            variant={
                                decision === 'not_received'
                                    ? 'destructive'
                                    : 'default'
                            }
                            disabled={form.processing}
                            data-test="confirm-payment-decision"
                        >
                            {form.processing && <Spinner />}
                            {t(`backoffice.payment_checks.${decision}.confirm`)}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
