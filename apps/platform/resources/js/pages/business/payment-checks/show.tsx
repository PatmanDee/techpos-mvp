import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import { PaymentActions, PaymentBadges } from '@/components/payment-decisions';
import type { Payment } from '@/components/payment-decisions';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import checks from '@/routes/business/payment-checks';

type Props = {
    payment: Payment;
    same_reference: Payment[];
    history: {
        id: string;
        result: string;
        label: string;
        reason: string;
        by: string | null;
        at: string;
    }[];
};

/**
 * PAY-10, ADR 0036: one electronic payment, the other payments that carry
 * its reference, and every check made on it, newest first.
 */
export default function PaymentCheck({
    payment,
    same_reference: sameReference,
    history,
}: Props) {
    const { t } = useTrans();
    const amount = `${payment.currency} ${payment.amount}`;
    const onAccount = t('backoffice.payment_checks.on_account');
    const details: [string, string][] = [
        ['method', payment.method],
        [
            'reference',
            payment.reference ?? t('backoffice.payment_checks.no_reference'),
        ],
        ['receipt', payment.receipt ?? onAccount],
        ['at', payment.at],
        ['by', payment.by ?? '—'],
        ['shop', payment.shop ?? '—'],
    ];

    return (
        <>
            <Head
                title={t('backoffice.payment_checks.show.title', { amount })}
            />

            <div className="space-y-6">
                <Button variant="ghost" asChild>
                    <Link href={checks.index()}>
                        <ArrowLeft />
                        {t('backoffice.payment_checks.show.back')}
                    </Link>
                </Button>

                <Card className="gap-6 p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="space-y-2">
                            <Heading
                                title={t(
                                    'backoffice.payment_checks.show.title',
                                    { amount },
                                )}
                            />
                            <PaymentBadges payment={payment} />
                            {payment.voided && (
                                <Hint>
                                    {t('backoffice.payment_checks.voided_hint')}
                                </Hint>
                            )}
                            {payment.own && (
                                <Hint>
                                    {t('backoffice.payment_checks.own')}
                                </Hint>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <PaymentActions payment={payment} />
                        </div>
                    </div>
                    <dl className="grid gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-3">
                        {details.map(([key, value]) => (
                            <div key={key}>
                                <dt className="text-[0.8125rem] text-muted-foreground">
                                    {t(`backoffice.payment_checks.show.${key}`)}
                                </dt>
                                <dd className="break-all">{value}</dd>
                            </div>
                        ))}
                    </dl>
                </Card>

                {sameReference.length > 0 && (
                    <Card className="gap-4 p-6" data-test="same-reference">
                        <div className="space-y-1">
                            <h2 className="text-lg font-medium">
                                {t(
                                    'backoffice.payment_checks.show.same_reference',
                                )}
                            </h2>
                            <Hint>
                                {t(
                                    'backoffice.payment_checks.show.same_reference_hint',
                                )}
                            </Hint>
                        </div>
                        <ul className="divide-y">
                            {sameReference.map((other) => (
                                <li
                                    key={other.id}
                                    className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3"
                                >
                                    <div>
                                        <Link
                                            href={checks.show(other.id)}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {other.receipt ?? onAccount}
                                        </Link>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {[other.at, other.by, other.shop]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </div>
                                    <PaymentBadges payment={other} />
                                    <span className="whitespace-nowrap tabular-nums">
                                        {other.currency} {other.amount}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}

                <Card className="gap-4 p-6">
                    <h2 className="text-lg font-medium">
                        {t('backoffice.payment_checks.show.history')}
                    </h2>
                    {history.length === 0 ? (
                        <p className="text-muted-foreground">
                            {t('backoffice.payment_checks.show.history_none')}
                        </p>
                    ) : (
                        <ol className="divide-y">
                            {history.map((check) => (
                                <li
                                    key={check.id}
                                    className="py-3"
                                    data-test="payment-history"
                                >
                                    <div className="font-medium">
                                        {check.label}
                                    </div>
                                    <div className="break-words">
                                        {check.reason}
                                    </div>
                                    <div className="text-[0.8125rem] text-muted-foreground">
                                        {check.at} ·{' '}
                                        {check.by ??
                                            t(
                                                'backoffice.payment_checks.someone',
                                            )}
                                    </div>
                                </li>
                            ))}
                        </ol>
                    )}
                </Card>
            </div>
        </>
    );
}

PaymentCheck.layout = {
    breadcrumbs: [
        { title: 'backoffice.payment_checks.title', href: checks.index() },
    ],
};
