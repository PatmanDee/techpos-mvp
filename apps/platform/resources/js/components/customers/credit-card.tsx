import { Link, useForm } from '@inertiajs/react';
import { BookOpen, FileText, Plus, Settings2 } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { DatePicker } from '@/components/ui/date-picker';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { statement } from '@/routes/business/customers';
import {
    adjust,
    opening,
    payment,
    settings,
} from '@/routes/business/customers/credit';

type Amount = { currency: string; minor: number; amount: string };

export type AccountEntry = {
    id: string;
    kind: string;
    amount: Amount;
    due_at: string | null;
    note: string | null;
    at: string;
};

export type Credit = {
    enabled: boolean;
    currency: string | null;
    limit: Amount | null;
    terms_days: number | null;
    balance: Amount | null;
    available: Amount | null;
    over_limit: boolean;
    entries: AccountEntry[];
    has_opening: boolean;
    can_manage: boolean;
    currencies: string[];
    methods: { key: string; label: string; needs_reference: boolean }[];
    /** Today in Harare, the latest date an opening balance may carry. */
    today: string;
};

type Dialogs = 'settings' | 'payment' | 'adjust' | 'opening' | null;

const money = (value: Amount): string => `${value.currency} ${value.amount}`;

/**
 * CRD-01 to CRD-03 and CRD-07, ADR 0033: a customer's credit book. What
 * they owe in the account currency, their limit and what they can still
 * buy, the latest entries, and (with "Manage credit") the terms, payments,
 * adjustments and the one opening balance from the paper book.
 */
export function CreditCard({
    customerId,
    customerName,
    credit,
}: {
    customerId: string;
    customerName: string;
    credit: Credit;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState<Dialogs>(null);
    const hasAccount = credit.currency !== null;
    const close = (): void => setOpen(null);

    return (
        <Card data-test="customer-credit">
            <CardHeader className="flex flex-row items-start justify-between gap-4">
                <div className="grid gap-1.5">
                    <CardTitle>{t('backoffice.credit.title')}</CardTitle>
                    <CardDescription>
                        {t('backoffice.credit.description')}
                    </CardDescription>
                </div>
                {credit.can_manage && (
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setOpen('settings')}
                            data-test="credit-settings"
                        >
                            <Settings2 />
                            {t('backoffice.credit.settings.open')}
                        </Button>
                        {hasAccount && (
                            <Button
                                size="sm"
                                onClick={() => setOpen('payment')}
                                data-test="credit-payment"
                            >
                                <Plus />
                                {t('backoffice.credit.payment.open')}
                            </Button>
                        )}
                    </div>
                )}
            </CardHeader>
            <CardContent className="space-y-5">
                {!hasAccount ? (
                    <div>
                        <p className="text-muted-foreground">
                            {t('backoffice.credit.off')}
                        </p>
                        {credit.can_manage && (
                            <p className="text-[0.875rem] text-muted-foreground">
                                {t('backoffice.credit.off_hint')}
                            </p>
                        )}
                    </div>
                ) : (
                    <Standing credit={credit} />
                )}
                {hasAccount && (
                    <div className="flex flex-wrap gap-2">
                        <Button variant="ghost" size="sm" asChild>
                            <Link
                                href={statement(customerId)}
                                data-test="credit-statement"
                            >
                                <FileText />
                                {t('backoffice.credit.statement.open')}
                            </Link>
                        </Button>
                        {credit.can_manage && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setOpen('adjust')}
                                data-test="credit-adjust"
                            >
                                {t('backoffice.credit.adjust.open')}
                            </Button>
                        )}
                        {credit.can_manage && !credit.has_opening && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setOpen('opening')}
                                data-test="credit-opening"
                            >
                                <BookOpen />
                                {t('backoffice.credit.opening.open')}
                            </Button>
                        )}
                    </div>
                )}
                {hasAccount && <Entries entries={credit.entries} />}
            </CardContent>
            {credit.can_manage && (
                <>
                    <SettingsDialog
                        customerId={customerId}
                        customerName={customerName}
                        credit={credit}
                        open={open === 'settings'}
                        onClose={close}
                    />
                    {hasAccount && (
                        <>
                            <PaymentDialog
                                customerId={customerId}
                                customerName={customerName}
                                credit={credit}
                                open={open === 'payment'}
                                onClose={close}
                            />
                            <AdjustDialog
                                customerId={customerId}
                                customerName={customerName}
                                currency={credit.currency ?? ''}
                                open={open === 'adjust'}
                                onClose={close}
                            />
                            <OpeningDialog
                                customerId={customerId}
                                customerName={customerName}
                                currency={credit.currency ?? ''}
                                today={credit.today}
                                open={open === 'opening'}
                                onClose={close}
                            />
                        </>
                    )}
                </>
            )}
        </Card>
    );
}

function Standing({ credit }: { credit: Credit }) {
    const { t } = useTrans();
    const balance = credit.balance;
    const label =
        balance === null || balance.minor === 0
            ? t('backoffice.credit.settled')
            : balance.minor > 0
              ? t('backoffice.credit.owes')
              : t('backoffice.credit.in_credit');
    const shown =
        balance === null
            ? null
            : { ...balance, amount: balance.amount.replace(/^-/, '') };

    return (
        <div className="space-y-3">
            <div>
                <div className="text-[0.8125rem] text-muted-foreground">
                    {label}
                </div>
                <div
                    className="text-2xl font-medium tabular-nums"
                    data-test="credit-balance"
                >
                    {shown === null ? '—' : money(shown)}
                    {credit.over_limit && (
                        <Badge
                            variant="destructive"
                            className="ml-2 align-middle"
                        >
                            {t('backoffice.credit.over_limit')}
                        </Badge>
                    )}
                </div>
            </div>
            <dl className="flex flex-wrap gap-x-8 gap-y-2 text-[0.875rem]">
                {credit.limit !== null && (
                    <div>
                        <dt className="text-muted-foreground">
                            {t('backoffice.credit.limit')}
                        </dt>
                        <dd className="tabular-nums">{money(credit.limit)}</dd>
                    </div>
                )}
                {credit.available !== null && (
                    <div>
                        <dt className="text-muted-foreground">
                            {t('backoffice.credit.available')}
                        </dt>
                        <dd className="tabular-nums">
                            {money(credit.available)}
                        </dd>
                    </div>
                )}
                {credit.terms_days !== null && (
                    <div>
                        <dt className="text-muted-foreground">
                            {t('backoffice.credit.settings.terms_days')}
                        </dt>
                        <dd>
                            {t('backoffice.credit.terms', {
                                count: credit.terms_days,
                            })}
                        </dd>
                    </div>
                )}
            </dl>
            {!credit.enabled && (
                <p className="text-[0.875rem] text-muted-foreground">
                    {t('backoffice.credit.turned_off')}
                </p>
            )}
        </div>
    );
}

function Entries({ entries }: { entries: AccountEntry[] }) {
    const { t } = useTrans();

    if (entries.length === 0) {
        return (
            <p className="text-muted-foreground">
                {t('backoffice.credit.none')}
            </p>
        );
    }

    return (
        <div className="space-y-2">
            <div className="text-[0.8125rem] text-muted-foreground">
                {t('backoffice.credit.latest')}
            </div>
            <ul className="divide-y">
                {entries.map((entry) => (
                    <li
                        key={entry.id}
                        className="flex flex-wrap items-baseline justify-between gap-x-4 py-2"
                        data-test="credit-entry"
                    >
                        <div className="min-w-0">
                            <div>
                                {t(`backoffice.credit.kinds.${entry.kind}`)}
                            </div>
                            <div className="text-[0.8125rem] break-words text-muted-foreground">
                                {formatMoment(entry.at)}
                                {entry.due_at &&
                                    ` · ${t('backoffice.credit.columns.due')} ${formatMoment(entry.due_at)}`}
                                {entry.note && ` · ${entry.note}`}
                            </div>
                        </div>
                        <div className="whitespace-nowrap tabular-nums">
                            {entry.amount.minor > 0 ? '+' : ''}
                            {money(entry.amount)}
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function FormDialog({
    open,
    onClose,
    onReset,
    title,
    description,
    onSubmit,
    processing,
    submit,
    cancel,
    test,
    children,
}: {
    open: boolean;
    onClose: () => void;
    onReset: () => void;
    title: string;
    description: string;
    onSubmit: (event: FormEvent) => void;
    processing: boolean;
    submit: string;
    cancel: string;
    test: string;
    children: ReactNode;
}) {
    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                    onReset();
                }
            }}
        >
            <DialogContent>
                <form onSubmit={onSubmit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>{description}</DialogDescription>
                    </DialogHeader>
                    {children}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {cancel}
                        </Button>
                        <Button
                            type="submit"
                            disabled={processing}
                            data-test={test}
                        >
                            {processing && <Spinner />}
                            {submit}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function AmountField({
    id,
    label,
    value,
    onChange,
    error,
    prefix,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    prefix?: string;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>
                {label}
                {prefix && ` (${prefix})`}
            </Label>
            <Input
                id={id}
                inputMode="decimal"
                autoComplete="off"
                placeholder="0.00"
                className="tabular-nums"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                aria-invalid={error !== undefined}
                data-test={id}
            />
            <InputError message={error} />
        </div>
    );
}

function CurrencyField({
    id,
    label,
    value,
    currencies,
    onChange,
    error,
    hint,
}: {
    id: string;
    label: string;
    value: string;
    currencies: string[];
    onChange: (value: string) => void;
    error?: string;
    hint?: string;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger
                    id={id}
                    className="w-full"
                    aria-invalid={error !== undefined}
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {currencies.map((code) => (
                        <SelectItem key={code} value={code}>
                            {code}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            {hint && (
                <p className="text-[0.8125rem] text-muted-foreground">{hint}</p>
            )}
            <InputError message={error} />
        </div>
    );
}

type DialogProps = {
    customerId: string;
    customerName: string;
    open: boolean;
    onClose: () => void;
};

function SettingsDialog({
    customerId,
    customerName,
    credit,
    open,
    onClose,
}: DialogProps & { credit: Credit }) {
    const { t } = useTrans();
    const fresh = () => ({
        enabled: credit.currency === null ? true : credit.enabled,
        currency: credit.currency ?? credit.currencies[0] ?? '',
        limit: credit.limit?.amount ?? '',
        terms_days: String(credit.terms_days ?? 30),
    });
    const form = useForm(fresh());

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(settings.url(customerId), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <FormDialog
            open={open}
            onClose={onClose}
            onReset={() => {
                form.setData(fresh());
                form.clearErrors();
            }}
            title={t('backoffice.credit.settings.title', {
                name: customerName,
            })}
            description={t('backoffice.credit.settings.description')}
            onSubmit={submit}
            processing={form.processing}
            submit={t('backoffice.credit.settings.submit')}
            cancel={t('backoffice.credit.settings.cancel')}
            test="save-credit-settings"
        >
            <div className="flex items-start gap-3">
                <Checkbox
                    id="credit-enabled"
                    checked={form.data.enabled}
                    onCheckedChange={(checked) =>
                        form.setData('enabled', checked === true)
                    }
                    data-test="credit-enabled"
                    className="mt-0.5"
                />
                <Label htmlFor="credit-enabled" className="leading-snug">
                    {t('backoffice.credit.settings.enabled')}
                </Label>
            </div>
            <CurrencyField
                id="credit-currency"
                label={t('backoffice.credit.settings.currency')}
                value={form.data.currency}
                currencies={credit.currencies}
                onChange={(value) => form.setData('currency', value)}
                error={form.errors.currency}
                hint={t('backoffice.credit.settings.currency_hint')}
            />
            <div className="grid grid-cols-2 gap-3">
                <div className="grid content-start gap-2">
                    <AmountField
                        id="credit-limit"
                        label={t('backoffice.credit.settings.limit')}
                        value={form.data.limit}
                        onChange={(value) => form.setData('limit', value)}
                        error={form.errors.limit}
                        prefix={form.data.currency}
                    />
                    <p className="text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.credit.settings.limit_hint')}
                    </p>
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="credit-terms">
                        {t('backoffice.credit.settings.terms_days')}
                    </Label>
                    <Input
                        id="credit-terms"
                        inputMode="numeric"
                        autoComplete="off"
                        className="tabular-nums"
                        value={form.data.terms_days}
                        onChange={(e) =>
                            form.setData('terms_days', e.target.value)
                        }
                        aria-invalid={form.errors.terms_days !== undefined}
                        data-test="credit-terms"
                    />
                    <InputError message={form.errors.terms_days} />
                </div>
            </div>
        </FormDialog>
    );
}

function PaymentDialog({
    customerId,
    customerName,
    credit,
    open,
    onClose,
}: DialogProps & { credit: Credit }) {
    const { t } = useTrans();
    const fresh = () => ({
        currency: credit.currency ?? '',
        amount: '',
        method: credit.methods[0]?.key ?? '',
        reference: '',
        key: crypto.randomUUID(),
    });
    const form = useForm(fresh());
    const needsReference =
        credit.methods.find((method) => method.key === form.data.method)
            ?.needs_reference ?? false;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(payment.url(customerId), {
            preserveScroll: true,
            onSuccess: () => {
                onClose();
                form.setData(fresh());
            },
        });
    };

    return (
        <FormDialog
            open={open}
            onClose={onClose}
            onReset={() => {
                form.setData(fresh());
                form.clearErrors();
            }}
            title={t('backoffice.credit.payment.title', { name: customerName })}
            description={t('backoffice.credit.payment.description')}
            onSubmit={submit}
            processing={form.processing}
            submit={t('backoffice.credit.payment.submit')}
            cancel={t('backoffice.credit.payment.cancel')}
            test="save-credit-payment"
        >
            <div className="grid grid-cols-[7rem_1fr] gap-3">
                <CurrencyField
                    id="payment-currency"
                    label={t('backoffice.credit.payment.currency')}
                    value={form.data.currency}
                    currencies={credit.currencies}
                    onChange={(value) => form.setData('currency', value)}
                    error={form.errors.currency}
                />
                <AmountField
                    id="payment-amount"
                    label={t('backoffice.credit.payment.amount')}
                    value={form.data.amount}
                    onChange={(value) => form.setData('amount', value)}
                    error={form.errors.amount}
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="payment-method">
                    {t('backoffice.credit.payment.method')}
                </Label>
                <Select
                    value={form.data.method}
                    onValueChange={(value) => form.setData('method', value)}
                >
                    <SelectTrigger
                        id="payment-method"
                        className="w-full"
                        aria-invalid={form.errors.method !== undefined}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {credit.methods.map((method) => (
                            <SelectItem key={method.key} value={method.key}>
                                {method.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <InputError message={form.errors.method} />
            </div>
            {needsReference && (
                <div className="grid gap-2">
                    <Label htmlFor="payment-reference">
                        {t('backoffice.credit.payment.reference')}
                    </Label>
                    <Input
                        id="payment-reference"
                        autoComplete="off"
                        maxLength={64}
                        value={form.data.reference}
                        onChange={(e) =>
                            form.setData('reference', e.target.value)
                        }
                        aria-invalid={form.errors.reference !== undefined}
                        data-test="payment-reference"
                    />
                    <p className="text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.credit.payment.reference_hint')}
                    </p>
                    <InputError message={form.errors.reference} />
                </div>
            )}
        </FormDialog>
    );
}

function AdjustDialog({
    customerId,
    customerName,
    currency,
    open,
    onClose,
}: DialogProps & { currency: string }) {
    const { t } = useTrans();
    const fresh = () => ({
        amount: '',
        direction: 'credit',
        note: '',
        key: crypto.randomUUID(),
    });
    const form = useForm(fresh());

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(adjust.url(customerId), {
            preserveScroll: true,
            onSuccess: () => {
                onClose();
                form.setData(fresh());
            },
        });
    };

    return (
        <FormDialog
            open={open}
            onClose={onClose}
            onReset={() => {
                form.setData(fresh());
                form.clearErrors();
            }}
            title={t('backoffice.credit.adjust.title', { name: customerName })}
            description={t('backoffice.credit.adjust.description')}
            onSubmit={submit}
            processing={form.processing}
            submit={t('backoffice.credit.adjust.submit')}
            cancel={t('backoffice.credit.adjust.cancel')}
            test="save-credit-adjustment"
        >
            <div className="grid gap-2">
                <Label>{t('backoffice.credit.adjust.direction')}</Label>
                <ToggleGroup
                    type="single"
                    variant="outline"
                    value={form.data.direction}
                    onValueChange={(value) =>
                        value !== '' && form.setData('direction', value)
                    }
                    className="w-full"
                >
                    <ToggleGroupItem value="credit" className="flex-1">
                        {t('backoffice.credit.adjust.credit')}
                    </ToggleGroupItem>
                    <ToggleGroupItem value="debit" className="flex-1">
                        {t('backoffice.credit.adjust.debit')}
                    </ToggleGroupItem>
                </ToggleGroup>
                <InputError message={form.errors.direction} />
            </div>
            <AmountField
                id="adjust-amount"
                label={t('backoffice.credit.adjust.amount')}
                value={form.data.amount}
                onChange={(value) => form.setData('amount', value)}
                error={form.errors.amount}
                prefix={currency}
            />
            <div className="grid gap-2">
                <Label htmlFor="adjust-note">
                    {t('backoffice.credit.adjust.note')}
                </Label>
                <Input
                    id="adjust-note"
                    autoComplete="off"
                    maxLength={255}
                    value={form.data.note}
                    onChange={(e) => form.setData('note', e.target.value)}
                    aria-invalid={form.errors.note !== undefined}
                    data-test="adjust-note"
                />
                <p className="text-[0.8125rem] text-muted-foreground">
                    {t('backoffice.credit.adjust.note_hint')}
                </p>
                <InputError message={form.errors.note} />
            </div>
        </FormDialog>
    );
}

function OpeningDialog({
    customerId,
    customerName,
    currency,
    today,
    open,
    onClose,
}: DialogProps & { currency: string; today: string }) {
    const { t } = useTrans();
    const fresh = () => ({ amount: '', on: today });
    const form = useForm(fresh());

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(opening.url(customerId), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <FormDialog
            open={open}
            onClose={onClose}
            onReset={() => {
                form.setData(fresh());
                form.clearErrors();
            }}
            title={t('backoffice.credit.opening.title', { name: customerName })}
            description={t('backoffice.credit.opening.description')}
            onSubmit={submit}
            processing={form.processing}
            submit={t('backoffice.credit.opening.submit')}
            cancel={t('backoffice.credit.opening.cancel')}
            test="save-credit-opening"
        >
            <div className="grid grid-cols-2 gap-3">
                <AmountField
                    id="opening-amount"
                    label={t('backoffice.credit.opening.amount')}
                    value={form.data.amount}
                    onChange={(value) => form.setData('amount', value)}
                    error={form.errors.amount}
                    prefix={currency}
                />
                <div className="grid content-start gap-2">
                    <Label htmlFor="opening-on">
                        {t('backoffice.credit.opening.on')}
                    </Label>
                    <DatePicker
                        id="opening-on"
                        value={form.data.on}
                        max={today}
                        clearable={false}
                        onChange={(value) => form.setData('on', value ?? today)}
                        invalid={form.errors.on !== undefined}
                        test="opening-on"
                    />
                    <InputError message={form.errors.on} />
                </div>
            </div>
        </FormDialog>
    );
}
