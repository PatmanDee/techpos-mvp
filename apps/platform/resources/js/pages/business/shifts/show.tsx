import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, MessageCircle, Printer, XCircle } from 'lucide-react';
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
import shifts from '@/routes/business/shifts';
import { StatusBadge } from './index';
import type { ShiftStatus } from './index';

const LINES = [
    'float',
    'sales',
    'refunds',
    'voids',
    'pay_ins',
    'pay_outs',
    'drops',
    'account_payments',
] as const;

type Cash = Record<(typeof LINES)[number], string> & {
    currency: string;
    expected: string;
    counted: string | null;
    variance: string | null;
    threshold: string;
    over: boolean;
};

type Summary = {
    id: string;
    status: ShiftStatus;
    shop: string;
    till: string;
    opened_by: string | null;
    opened_at: string;
    closed_by: string | null;
    closed_at: string | null;
    cash: Cash[];
    approval: { by: string | null; reason: string } | null;
    methods: {
        method: string;
        currency: string;
        amount: string;
        unverified: boolean;
        /** What was taken, by result, where the method is checked (ADR 0036). */
        checks?: {
            accepted: string;
            not_received: string;
            unverified: string;
        };
    }[];
    counts: { sales: number; refunds: number; voids: number; no_sales: number };
    cashiers: { name: string; sales: number }[];
    events: {
        id: string;
        at: string;
        kind: 'pay_in' | 'pay_out' | 'drop' | 'no_sale';
        currency: string | null;
        amount: string | null;
        reason: string | null;
        note: string | null;
        by: string | null;
    }[];
    flags: string[];
    whatsapp: string | null;
};

const isZero = (amount: string): boolean => /^-?0(\.0+)?$/.test(amount);

/**
 * SHF-08, SHF-09, ADR 0034: one shift's cash-up. Per currency, the float
 * and every cash movement to what was expected, then what was counted and
 * the difference; other payment methods (not checked against the provider,
 * or split by result, ADR 0036); counts, cashiers, cash paid in and out, and anything flagged.
 * Laid out to print, and to send to the owner's own WhatsApp.
 */
export default function ShiftShow({
    summary,
    method_labels,
    can_close,
}: {
    summary: Summary;
    method_labels: Record<string, string>;
    can_close: boolean;
}) {
    const { t } = useTrans();
    const [closing, setClosing] = useState(false);

    return (
        <>
            <Head
                title={t('backoffice.shifts.summary.title', {
                    till: summary.till,
                })}
            />

            <div className="space-y-6">
                <div className="flex flex-wrap items-center gap-3 print:hidden">
                    <Button variant="ghost" asChild>
                        <Link href={shifts.index()}>
                            <ArrowLeft />
                            {t('backoffice.shifts.summary.back')}
                        </Link>
                    </Button>
                    <div className="flex flex-wrap gap-3 sm:ml-auto">
                        {can_close && summary.status === 'open' && (
                            <Button
                                variant="outline"
                                onClick={() => setClosing(true)}
                                data-test="close-shift"
                            >
                                <XCircle />
                                {t('backoffice.shifts.close.button')}
                            </Button>
                        )}
                        {summary.whatsapp !== null ? (
                            <Button variant="outline" asChild>
                                <a
                                    href={summary.whatsapp}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    data-test="shift-whatsapp"
                                >
                                    <MessageCircle />
                                    {t('backoffice.shifts.summary.whatsapp')}
                                </a>
                            </Button>
                        ) : (
                            <span className="self-center text-[0.8125rem] text-muted-foreground">
                                {t('backoffice.shifts.summary.whatsapp_none')}
                            </span>
                        )}
                        <Button
                            onClick={() => window.print()}
                            data-test="print-shift"
                        >
                            <Printer />
                            {t('backoffice.shifts.summary.print')}
                        </Button>
                    </div>
                </div>

                <article
                    data-print-page
                    className="space-y-6 rounded-lg border bg-card p-4 text-[0.875rem] sm:p-6 print:rounded-none print:border-0 print:p-0"
                >
                    <header className="space-y-3">
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="text-lg font-semibold">
                                {t('backoffice.shifts.summary.title', {
                                    till: summary.till,
                                })}
                            </h1>
                            <StatusBadge status={summary.status} />
                        </div>
                        <dl className="grid gap-x-6 gap-y-1 sm:grid-cols-2">
                            <Fact
                                label={t('backoffice.shifts.summary.shop')}
                                value={summary.shop}
                            />
                            <Fact
                                label={t('backoffice.shifts.summary.opened')}
                                value={`${summary.opened_at}${summary.opened_by ? ` · ${summary.opened_by}` : ''}`}
                            />
                            {summary.closed_at !== null && (
                                <Fact
                                    label={t(
                                        'backoffice.shifts.summary.closed',
                                    )}
                                    value={`${summary.closed_at}${summary.closed_by ? ` · ${summary.closed_by}` : ''}`}
                                />
                            )}
                        </dl>
                    </header>

                    {summary.flags.length > 0 && (
                        <section
                            className="rounded-md border border-warning/40 bg-warning/10 p-3"
                            data-test="shift-flags"
                        >
                            <h2 className="font-medium">
                                {t('backoffice.shifts.summary.flags')}
                            </h2>
                            <ul className="mt-1 list-disc pl-5">
                                {summary.flags.map((flag) => (
                                    <li key={flag}>
                                        {t(`backoffice.shifts.flags.${flag}`)}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <div className="grid gap-6 md:grid-cols-2">
                        {summary.cash.map((cash) => (
                            <section
                                key={cash.currency}
                                className="space-y-2"
                                data-test={`shift-cash-${cash.currency}`}
                            >
                                <h2 className="font-medium">
                                    {t('backoffice.shifts.summary.cash', {
                                        currency: cash.currency,
                                    })}
                                </h2>
                                <dl className="divide-y">
                                    {LINES.filter(
                                        (line) =>
                                            line === 'float' ||
                                            !isZero(cash[line]),
                                    ).map((line) => (
                                        <Amount
                                            key={line}
                                            label={t(
                                                `backoffice.shifts.summary.lines.${line}`,
                                            )}
                                            value={cash[line]}
                                        />
                                    ))}
                                    <Amount
                                        strong
                                        label={t(
                                            'backoffice.shifts.summary.lines.expected',
                                        )}
                                        value={cash.expected}
                                    />
                                    {cash.counted !== null &&
                                    cash.variance !== null ? (
                                        <>
                                            <Amount
                                                strong
                                                label={t(
                                                    'backoffice.shifts.summary.lines.counted',
                                                )}
                                                value={cash.counted}
                                            />
                                            <Amount
                                                strong
                                                tone={
                                                    cash.over
                                                        ? 'text-destructive'
                                                        : undefined
                                                }
                                                label={t(
                                                    'backoffice.shifts.summary.lines.variance',
                                                )}
                                                value={cash.variance}
                                            />
                                        </>
                                    ) : (
                                        <p className="py-2 text-muted-foreground">
                                            {t(
                                                'backoffice.shifts.summary.still_open',
                                            )}
                                        </p>
                                    )}
                                </dl>
                                <p className="text-[0.8125rem] text-muted-foreground">
                                    {t(
                                        'backoffice.shifts.summary.lines.threshold',
                                    )}
                                    : {cash.threshold}
                                    {cash.over && (
                                        <Badge
                                            variant="destructive"
                                            className="ml-2"
                                        >
                                            {t(
                                                'backoffice.shifts.summary.over',
                                            )}
                                        </Badge>
                                    )}
                                </p>
                            </section>
                        ))}
                    </div>

                    {summary.approval !== null && (
                        <p data-test="shift-approval">
                            {summary.approval.by !== null
                                ? t('backoffice.shifts.summary.approved', {
                                      by: summary.approval.by,
                                      reason: summary.approval.reason,
                                  })
                                : t(
                                      'backoffice.shifts.summary.approved_reason',
                                      { reason: summary.approval.reason },
                                  )}
                        </p>
                    )}

                    <section className="space-y-2">
                        <h2 className="font-medium">
                            {t('backoffice.shifts.summary.methods')}
                        </h2>
                        {summary.methods.length === 0 ? (
                            <p className="text-muted-foreground">
                                {t('backoffice.shifts.summary.methods_none')}
                            </p>
                        ) : (
                            <dl className="divide-y md:w-1/2">
                                {summary.methods.map((method) => (
                                    <Amount
                                        key={`${method.method}-${method.currency}`}
                                        label={
                                            <>
                                                {method_labels[method.method] ??
                                                    method.method}
                                                {method.unverified && (
                                                    <span className="block text-[0.75rem] text-muted-foreground">
                                                        {method.checks ===
                                                        undefined
                                                            ? t(
                                                                  'backoffice.shifts.summary.unverified',
                                                              )
                                                            : t(
                                                                  'backoffice.shifts.summary.checks',
                                                                  method.checks,
                                                              )}
                                                    </span>
                                                )}
                                            </>
                                        }
                                        value={`${method.currency} ${method.amount}`}
                                    />
                                ))}
                            </dl>
                        )}
                    </section>

                    <div className="grid gap-6 md:grid-cols-2">
                        <section className="space-y-2">
                            <h2 className="font-medium">
                                {t('backoffice.shifts.summary.counts')}
                            </h2>
                            <dl className="divide-y">
                                {(
                                    [
                                        'sales',
                                        'refunds',
                                        'voids',
                                        'no_sales',
                                    ] as const
                                ).map((key) => (
                                    <Amount
                                        key={key}
                                        label={t(
                                            `backoffice.shifts.summary.count_lines.${key}`,
                                        )}
                                        value={String(summary.counts[key])}
                                    />
                                ))}
                            </dl>
                        </section>
                        {summary.cashiers.length > 0 && (
                            <section className="space-y-2">
                                <h2 className="font-medium">
                                    {t('backoffice.shifts.summary.cashiers')}
                                </h2>
                                <dl className="divide-y">
                                    {summary.cashiers.map((cashier) => (
                                        <Amount
                                            key={cashier.name}
                                            label={cashier.name}
                                            value={t(
                                                'backoffice.shifts.summary.cashier_sales',
                                                { count: cashier.sales },
                                            )}
                                        />
                                    ))}
                                </dl>
                            </section>
                        )}
                    </div>

                    <section className="space-y-2">
                        <h2 className="font-medium">
                            {t('backoffice.shifts.summary.events')}
                        </h2>
                        {summary.events.length === 0 ? (
                            <p className="text-muted-foreground">
                                {t('backoffice.shifts.summary.events_none')}
                            </p>
                        ) : (
                            <ul className="divide-y" data-test="shift-events">
                                {summary.events.map((event) => (
                                    <li
                                        key={event.id}
                                        className="flex flex-wrap justify-between gap-x-4 gap-y-1 py-2"
                                    >
                                        <span>
                                            <span className="font-medium">
                                                {t(
                                                    `backoffice.shifts.kinds.${event.kind}`,
                                                )}
                                            </span>
                                            {event.reason !== null &&
                                                ` · ${t(`backoffice.shifts.reasons.${event.reason}`)}`}
                                            {event.note !== null &&
                                                ` · ${event.note}`}
                                            <span className="block text-[0.8125rem] text-muted-foreground">
                                                {event.at}
                                                {event.by !== null &&
                                                    ` · ${event.by}`}
                                            </span>
                                        </span>
                                        {event.amount !== null && (
                                            <span className="tabular-nums">
                                                {event.currency} {event.amount}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </article>
            </div>

            {can_close && (
                <CloseDialog
                    shiftId={summary.id}
                    open={closing}
                    onOpenChange={setClosing}
                />
            )}
        </>
    );
}

function Fact({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex gap-2">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{value}</dd>
        </div>
    );
}

function Amount({
    label,
    value,
    strong = false,
    tone,
}: {
    label: React.ReactNode;
    value: string;
    strong?: boolean;
    tone?: string;
}) {
    return (
        <div
            className={`flex justify-between gap-4 py-1.5 ${strong ? 'font-medium' : ''} ${tone ?? ''}`}
        >
            <dt>{label}</dt>
            <dd className="text-right whitespace-nowrap tabular-nums">
                {value}
            </dd>
        </div>
    );
}

function CloseDialog({
    shiftId,
    open,
    onOpenChange,
}: {
    shiftId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const form = useForm({ reason: '' });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(shifts.close.url(shiftId), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.shifts.close.title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.shifts.close.body')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="close-reason">
                            {t('backoffice.shifts.close.reason')}
                        </Label>
                        <Input
                            id="close-reason"
                            autoComplete="off"
                            maxLength={255}
                            placeholder={t(
                                'backoffice.shifts.close.reason_hint',
                            )}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                            aria-invalid={form.errors.reason !== undefined}
                        />
                        <InputError message={form.errors.reason} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('backoffice.shifts.close.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            data-test="confirm-close-shift"
                        >
                            {form.processing && <Spinner />}
                            {t('backoffice.shifts.close.confirm')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

ShiftShow.layout = {
    breadcrumbs: [{ title: 'backoffice.shifts.title', href: shifts.index() }],
};
