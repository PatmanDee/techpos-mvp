import { Head, router } from '@inertiajs/react';
import { BellRing, MessageCircle, Printer } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatDay, formatHarareDay } from '@/lib/format';
import customers from '@/routes/business/customers';
import {
    reminder as sendReminder,
    statement as sendStatement,
} from '@/routes/business/customers/messages';

type Amount = { currency: string; minor: number; amount: string };

type Line = {
    id: string;
    at: string;
    kind: string;
    reference: string | null;
    note: string | null;
    due_at: string | null;
    original: Amount | null;
    amount: Amount;
    balance: Amount;
};

type Aging = Record<
    | 'days_0_30'
    | 'days_31_60'
    | 'days_61_90'
    | 'days_90_plus'
    | 'overdue'
    | 'unapplied',
    Amount
>;

type Props = {
    business: { name: string; address: string | null };
    customer: { id: string; name: string; phone: string | null };
    currency: string;
    from: string;
    to: string;
    terms_days: number | null;
    opening: Amount;
    lines: Line[];
    closing: Amount;
    aging: Aging;
    can_message: boolean;
};

const AGES = ['days_0_30', 'days_31_60', 'days_61_90', 'days_90_plus'] as const;

const money = (value: Amount): string => `${value.currency} ${value.amount}`;

/**
 * CRD-04, ADR 0033 part 8: a customer's statement for a period, to print
 * or save as PDF from the browser: what they owed at the start, each entry
 * with its receipt or reference and the running balance, what they owe at
 * the end, by age, and how much is overdue. Sending it, or a reminder of
 * what is overdue, opens WhatsApp (NOT-01).
 */
export default function Statement({
    business,
    customer,
    currency,
    from,
    to,
    terms_days,
    opening,
    lines,
    closing,
    aging,
    can_message,
}: Props) {
    const { t } = useTrans();
    const [sending, setSending] = useState(false);

    const show = (range: { from: string; to: string }): void =>
        router.get(
            customers.statement({ customer: customer.id }, { query: range }),
            {},
            { preserveState: true, replace: true },
        );

    const send = (url: string): void =>
        router.post(
            url,
            { key: crypto.randomUUID() },
            {
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
            },
        );

    return (
        <>
            <Head
                title={t('backoffice.credit.statement.title', {
                    name: customer.name,
                })}
            />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end gap-3 print:hidden">
                    <div className="grid gap-2">
                        <Label htmlFor="statement-from">
                            {t('backoffice.credit.statement.from')}
                        </Label>
                        <DatePicker
                            id="statement-from"
                            value={from}
                            max={to}
                            clearable={false}
                            onChange={(value) =>
                                value !== null && show({ from: value, to })
                            }
                            className="w-44"
                            test="statement-from"
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="statement-to">
                            {t('backoffice.credit.statement.to')}
                        </Label>
                        <DatePicker
                            id="statement-to"
                            value={to}
                            min={from}
                            clearable={false}
                            onChange={(value) =>
                                value !== null && show({ from, to: value })
                            }
                            className="w-44"
                            test="statement-to"
                        />
                    </div>
                    <div className="flex flex-wrap gap-2 sm:ml-auto">
                        {can_message && (
                            <>
                                <Button
                                    variant="outline"
                                    disabled={sending}
                                    title={t(
                                        'backoffice.credit.statement.send_hint',
                                    )}
                                    onClick={() =>
                                        send(sendStatement.url(customer.id))
                                    }
                                    data-test="send-statement"
                                >
                                    {sending ? <Spinner /> : <MessageCircle />}
                                    {t('backoffice.credit.statement.send')}
                                </Button>
                                {aging.overdue.minor > 0 && (
                                    <Button
                                        variant="outline"
                                        disabled={sending}
                                        onClick={() =>
                                            send(sendReminder.url(customer.id))
                                        }
                                        data-test="send-reminder"
                                    >
                                        <BellRing />
                                        {t(
                                            'backoffice.credit.statement.remind',
                                        )}
                                    </Button>
                                )}
                            </>
                        )}
                        <Button
                            onClick={() => window.print()}
                            title={t('backoffice.credit.statement.print_hint')}
                            data-test="print-statement"
                        >
                            <Printer />
                            {t('backoffice.credit.statement.print')}
                        </Button>
                    </div>
                </div>

                <article
                    data-print-page
                    className="space-y-6 rounded-lg border bg-card p-6 text-[0.875rem] print:rounded-none print:border-0 print:p-0"
                >
                    <header className="flex flex-wrap justify-between gap-4">
                        <div>
                            <div className="text-lg font-semibold">
                                {business.name}
                            </div>
                            {business.address && (
                                <div className="whitespace-pre-line text-muted-foreground">
                                    {business.address}
                                </div>
                            )}
                        </div>
                        <div className="text-right">
                            <div className="text-lg font-semibold">
                                {t('backoffice.credit.statement.heading')}
                            </div>
                            <div className="text-muted-foreground">
                                {t('backoffice.credit.statement.period', {
                                    from: formatDay(from),
                                    to: formatDay(to),
                                })}
                            </div>
                        </div>
                    </header>

                    <dl className="grid gap-4 sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground">
                                {t('backoffice.credit.statement.customer')}
                            </dt>
                            <dd className="font-medium">{customer.name}</dd>
                            {customer.phone && <dd>{customer.phone}</dd>}
                        </div>
                        {terms_days !== null && (
                            <div>
                                <dt className="text-muted-foreground">
                                    {t('backoffice.credit.statement.terms')}
                                </dt>
                                <dd>
                                    {t('backoffice.credit.terms', {
                                        count: terms_days,
                                    })}
                                </dd>
                            </div>
                        )}
                        <div>
                            <dt className="text-muted-foreground">
                                {closing.minor < 0
                                    ? t('backoffice.credit.statement.in_credit')
                                    : t('backoffice.credit.statement.closing')}
                            </dt>
                            <dd
                                className="text-xl font-semibold tabular-nums"
                                data-test="statement-closing"
                            >
                                {money({
                                    ...closing,
                                    amount: closing.amount.replace(/^-/, ''),
                                })}
                            </dd>
                            {aging.overdue.minor > 0 && (
                                <dd className="text-destructive tabular-nums">
                                    {t('backoffice.credit.statement.overdue')}:{' '}
                                    {money(aging.overdue)}
                                </dd>
                            )}
                        </div>
                    </dl>

                    <table className="w-full border-collapse">
                        <thead>
                            <tr className="border-b text-left text-[0.8125rem] text-muted-foreground">
                                <th className="py-2 pr-3 font-medium">
                                    {t(
                                        'backoffice.credit.statement.columns.date',
                                    )}
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    {t(
                                        'backoffice.credit.statement.columns.what',
                                    )}
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    {t(
                                        'backoffice.credit.statement.columns.due',
                                    )}
                                </th>
                                <th className="py-2 pr-3 text-right font-medium">
                                    {t(
                                        'backoffice.credit.statement.columns.amount',
                                    )}{' '}
                                    ({currency})
                                </th>
                                <th className="py-2 text-right font-medium">
                                    {t(
                                        'backoffice.credit.statement.columns.balance',
                                    )}{' '}
                                    ({currency})
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            <tr>
                                <td className="py-2 pr-3">{formatDay(from)}</td>
                                <td className="py-2 pr-3" colSpan={3}>
                                    {t('backoffice.credit.statement.opening')}
                                </td>
                                <td className="py-2 text-right tabular-nums">
                                    {opening.amount}
                                </td>
                            </tr>
                            {lines.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="py-4 text-center text-muted-foreground"
                                    >
                                        {t('backoffice.credit.statement.none')}
                                    </td>
                                </tr>
                            )}
                            {lines.map((line) => (
                                <tr key={line.id} data-test="statement-line">
                                    <td className="py-2 pr-3 whitespace-nowrap">
                                        {formatHarareDay(line.at)}
                                    </td>
                                    <td className="py-2 pr-3">
                                        <div>
                                            {t(
                                                `backoffice.credit.kinds.${line.kind}`,
                                            )}
                                            {line.reference &&
                                                ` · ${line.reference}`}
                                        </div>
                                        {(line.original || line.note) && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {line.original &&
                                                    t(
                                                        'backoffice.credit.statement.converted',
                                                        {
                                                            amount: money({
                                                                ...line.original,
                                                                amount: line.original.amount.replace(
                                                                    /^-/,
                                                                    '',
                                                                ),
                                                            }),
                                                        },
                                                    )}
                                                {line.original &&
                                                    line.note &&
                                                    ' · '}
                                                {line.note}
                                            </div>
                                        )}
                                    </td>
                                    <td className="py-2 pr-3 whitespace-nowrap">
                                        {line.due_at
                                            ? formatHarareDay(line.due_at)
                                            : ''}
                                    </td>
                                    <td className="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                        {line.amount.amount}
                                    </td>
                                    <td className="py-2 text-right whitespace-nowrap tabular-nums">
                                        {line.balance.amount}
                                    </td>
                                </tr>
                            ))}
                            <tr className="font-semibold">
                                <td className="py-2 pr-3">{formatDay(to)}</td>
                                <td className="py-2 pr-3" colSpan={3}>
                                    {t('backoffice.credit.statement.closing')}
                                </td>
                                <td className="py-2 text-right tabular-nums">
                                    {closing.amount}
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <section className="space-y-2">
                        <div className="text-[0.8125rem] text-muted-foreground">
                            {t('backoffice.credit.statement.aging')}
                        </div>
                        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-5">
                            {AGES.map((age) => (
                                <div key={age}>
                                    <dt className="text-muted-foreground">
                                        {t(
                                            `backoffice.credit_book.columns.${age}`,
                                        )}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {money(aging[age])}
                                    </dd>
                                </div>
                            ))}
                            <div>
                                <dt className="text-muted-foreground">
                                    {t(
                                        'backoffice.credit_book.columns.overdue',
                                    )}
                                </dt>
                                <dd className="font-medium tabular-nums">
                                    {money(aging.overdue)}
                                </dd>
                            </div>
                        </dl>
                    </section>
                </article>
            </div>
        </>
    );
}

Statement.layout = {
    breadcrumbs: [
        { title: 'backoffice.customers.title', href: customers.index() },
    ],
};
