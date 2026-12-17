import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Banknote, CreditCard, Percent } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { DateTimePicker, todayDay } from '@/components/ui/date-time-picker';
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
import { useTrans } from '@/hooks/use-trans';
import { formatHarare } from '@/lib/format';
import {
    ruleValue,
    type FeeRule,
    type PaymentMethodItem,
    type PriceRule,
} from '@/lib/payment-rules';
import paymentMethodRoutes, {
    archive,
    index,
    restore,
    update,
} from '@/routes/business/payment-methods';

type Rule = {
    rule: 'price' | 'fee';
    currency: string;
    type: 'surcharge' | 'discount' | null;
    percent: string;
    fixed: string;
    business_bears_imtt: boolean | null;
};

type Props = {
    method: PaymentMethodItem;
    currencies: string[];
    saleCurrencies: string[];
    /** IMTT in force today per currency the method takes, as percentage strings. */
    imtt: Record<string, string>;
    prices: (PriceRule & { since: string })[];
    fees: (FeeRule & { since: string })[];
    scheduled: (Rule & { at: string })[];
    history: (Rule & {
        effective_at: string;
        saved_at: string;
        by: string | null;
    })[];
};

/**
 * PAY-01 to PAY-12, CUR-09, ADR 0019: one payment method: its settings, its
 * price (a surcharge or discount per sale currency) and the fees the
 * business pays on it. Rules start now or at a later Harare time and are
 * never edited: a new one replaces them.
 */
export default function PaymentMethod({
    method,
    currencies,
    saleCurrencies,
    imtt,
    prices,
    fees,
    scheduled,
    history,
}: Props) {
    const { t } = useTrans();
    const describe = useRuleText();

    return (
        <>
            <Head title={method.name} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={method.name}
                        description={t(
                            `backoffice.payment_methods.kinds.${method.kind}`,
                        )}
                    />
                    <div className="flex gap-2">
                        <Button variant="outline" asChild>
                            <Link href={index()}>
                                {t('backoffice.payment_methods.all')}
                            </Link>
                        </Button>
                        {method.key === null &&
                            (method.archived ? (
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            restore.url(method.id),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {t('backoffice.payment_methods.restore')}
                                </Button>
                            ) : (
                                <ConfirmAction
                                    url={archive.url(method.id)}
                                    trigger={
                                        <Button variant="outline">
                                            {t(
                                                'backoffice.payment_methods.archive',
                                            )}
                                        </Button>
                                    }
                                    title={t(
                                        'backoffice.payment_methods.archive_title',
                                        { name: method.name },
                                    )}
                                    description={t(
                                        'backoffice.payment_methods.archive_description',
                                    )}
                                    confirmLabel={t(
                                        'backoffice.payment_methods.archive',
                                    )}
                                    errorKey="method"
                                    test="archive-method"
                                />
                            ))}
                    </div>
                </div>

                <SettingsForm method={method} currencies={currencies} />

                <Card data-test="method-price">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.payment_methods.price_title')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.payment_methods.price_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <InForce
                            rows={prices.map((row) => ({
                                key: row.currency,
                                text: describe({
                                    ...row,
                                    rule: 'price',
                                    business_bears_imtt: null,
                                }),
                                since: row.since,
                            }))}
                        />
                        {saleCurrencies.length > 0 && (
                            <PriceForm
                                methodId={method.id}
                                saleCurrencies={saleCurrencies}
                            />
                        )}
                    </CardContent>
                </Card>

                <Card data-test="method-fees">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.payment_methods.fees_title')}
                        </CardTitle>
                        <CardDescription>
                            {method.has_fees
                                ? t('backoffice.payment_methods.fees_hint')
                                : t('backoffice.payment_methods.no_fees')}
                        </CardDescription>
                    </CardHeader>
                    {method.has_fees && (
                        <CardContent className="space-y-6">
                            <InForce
                                rows={fees.map((row) => ({
                                    key: row.currency,
                                    text: describe({
                                        ...row,
                                        rule: 'fee',
                                        type: null,
                                    }),
                                    since: row.since,
                                }))}
                            />
                            {method.currencies.length > 0 && (
                                <FeeForm
                                    methodId={method.id}
                                    currencies={method.currencies}
                                    imtt={imtt}
                                />
                            )}
                        </CardContent>
                    )}
                </Card>

                {scheduled.length > 0 && (
                    <Card data-test="method-scheduled">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.payment_methods.scheduled')}
                            </CardTitle>
                            <CardDescription>
                                {t('backoffice.payment_methods.scheduled_hint')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <ul className="space-y-2 text-sm">
                                {scheduled.map((row) => (
                                    <li
                                        key={`${row.rule}-${row.currency}-${row.at}`}
                                        className="flex flex-wrap items-baseline gap-x-3"
                                    >
                                        <span className="w-40 tabular-nums">
                                            {formatHarare(row.at)}
                                        </span>
                                        <span>{describe(row)}</span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                <Card data-test="method-history">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.payment_methods.history')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {history.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('backoffice.payment_methods.empty_history')}
                            </p>
                        ) : (
                            <ul className="space-y-2 text-sm">
                                {history.map((row, i) => (
                                    <li
                                        key={i}
                                        className="flex flex-wrap items-baseline gap-x-3"
                                    >
                                        <span className="tabular-nums">
                                            {t(
                                                'backoffice.payment_methods.history_entry',
                                                {
                                                    rule: describe(row),
                                                    time: formatHarare(
                                                        row.effective_at,
                                                    ),
                                                },
                                            )}
                                        </span>
                                        {row.by && (
                                            <span className="text-xs text-muted-foreground">
                                                {t(
                                                    'backoffice.payment_methods.by',
                                                    { name: row.by },
                                                )}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

/** "Surcharge 3% (USD)", "Fee 1% + 0.10 plus IMTT (ZWG)", "Discount none (USD)". */
function useRuleText(): (rule: Rule) => string {
    const { t } = useTrans();

    return (rule) => {
        const value =
            ruleValue(rule.percent, rule.fixed) ??
            (rule.business_bears_imtt
                ? null
                : t('backoffice.payment_methods.nothing'));
        const imtt = rule.business_bears_imtt
            ? t('backoffice.payment_methods.plus_imtt')
            : null;
        const key =
            rule.rule === 'fee'
                ? 'backoffice.payment_methods.fee_value'
                : rule.type === 'discount'
                  ? 'backoffice.payment_methods.discount_value'
                  : 'backoffice.payment_methods.surcharge_value';

        return t(key, {
            value: [value, imtt].filter(Boolean).join(' '),
            currency: rule.currency,
        });
    };
}

function InForce({
    rows,
}: {
    rows: { key: string; text: string; since: string }[];
}) {
    const { t } = useTrans();

    return (
        <div className="space-y-2">
            <h3 className="text-sm font-medium">
                {t('backoffice.payment_methods.in_force')}
            </h3>
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('backoffice.payment_methods.none_in_force')}
                </p>
            ) : (
                <ul className="space-y-1 text-sm">
                    {rows.map((row) => (
                        <li
                            key={row.key}
                            className="flex flex-wrap items-baseline gap-x-3"
                        >
                            <span className="font-medium tabular-nums">
                                {row.text}
                            </span>
                            <span className="text-xs text-muted-foreground">
                                {t('backoffice.payment_methods.since', {
                                    time: formatHarare(row.since),
                                })}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function SettingsForm({
    method,
    currencies,
}: {
    method: PaymentMethodItem;
    currencies: string[];
}) {
    const { t } = useTrans();
    const form = useForm({
        name: method.key === null ? method.name : '',
        enabled: method.enabled,
        currencies: method.currencies,
        needs_reference: method.needs_reference,
        checked: method.checked,
    });
    const { auth } = usePage().props;
    const errors = form.errors as Record<string, string | undefined>;

    const toggle = (currency: string, on: boolean): void =>
        form.setData(
            'currencies',
            on
                ? currencies.filter(
                      (code) =>
                          code === currency ||
                          form.data.currencies.includes(code),
                  )
                : form.data.currencies.filter((code) => code !== currency),
        );

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(update.url(method.id), { preserveScroll: true });
    };

    return (
        <Card data-test="method-settings">
            <CardHeader>
                <CardTitle>
                    {t('backoffice.payment_methods.settings')}
                </CardTitle>
                <CardDescription>
                    {method.gives_change
                        ? t('backoffice.payment_methods.change_cash')
                        : t('backoffice.payment_methods.change_never')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    {method.key === null && (
                        <div className="grid max-w-sm gap-2">
                            <Label htmlFor="method-name">
                                {t('backoffice.payment_methods.name')}
                            </Label>
                            <Input
                                icon={CreditCard}
                                id="method-name"
                                required
                                maxLength={40}
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                            />
                            <InputError message={errors.name} />
                        </div>
                    )}

                    <div className="space-y-1">
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="method-enabled"
                                checked={form.data.enabled}
                                onCheckedChange={(checked) =>
                                    form.setData('enabled', checked === true)
                                }
                            />
                            <Label htmlFor="method-enabled">
                                {t('backoffice.payment_methods.enabled')}
                            </Label>
                        </div>
                        <InputError message={errors.enabled} />
                    </div>

                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">
                            {t('backoffice.payment_methods.currencies')}
                        </legend>
                        <div className="flex flex-wrap gap-x-6 gap-y-2">
                            {currencies.map((currency) => (
                                <div
                                    key={currency}
                                    className="flex items-center gap-2"
                                >
                                    <Checkbox
                                        id={`method-${currency}`}
                                        checked={form.data.currencies.includes(
                                            currency,
                                        )}
                                        onCheckedChange={(checked) =>
                                            toggle(currency, checked === true)
                                        }
                                    />
                                    <Label htmlFor={`method-${currency}`}>
                                        {currency}
                                    </Label>
                                </div>
                            ))}
                        </div>
                        <InputError message={errors.currencies} />
                    </fieldset>

                    {method.takes_reference && (
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="method-reference"
                                checked={form.data.needs_reference}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'needs_reference',
                                        checked === true,
                                    )
                                }
                            />
                            <Label htmlFor="method-reference">
                                {t(
                                    'backoffice.payment_methods.needs_reference',
                                )}
                            </Label>
                        </div>
                    )}

                    {method.takes_reference &&
                        auth.features.includes('payment_checks') && (
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="method-checked"
                                    checked={form.data.checked}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'checked',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label htmlFor="method-checked">
                                    {t('backoffice.payment_methods.checked')}
                                </Label>
                            </div>
                        )}

                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {t('backoffice.common.save')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

function CurrencySelect({
    id,
    label,
    value,
    options,
    onChange,
    error,
}: {
    id: string;
    label: string;
    value: string;
    options: string[];
    onChange: (value: string) => void;
    error?: string;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger id={id} className="w-28">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option} value={option}>
                            {option}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <InputError message={error} />
        </div>
    );
}

function AmountFields({
    idPrefix,
    currency,
    percent,
    fixed,
    onPercent,
    onFixed,
    errors,
}: {
    idPrefix: string;
    currency: string;
    percent: string;
    fixed: string;
    onPercent: (value: string) => void;
    onFixed: (value: string) => void;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTrans();

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-percent`}>
                    {t('backoffice.payment_methods.percent')}
                </Label>
                <div className="flex items-center gap-1">
                    <Input
                        icon={Percent}
                        id={`${idPrefix}-percent`}
                        inputMode="decimal"
                        className="w-28"
                        placeholder="0"
                        value={percent}
                        onChange={(e) => onPercent(e.target.value)}
                    />
                    <span className="text-sm text-muted-foreground">%</span>
                </div>
                <InputError message={errors.percent} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-fixed`}>
                    {t('backoffice.payment_methods.fixed', { currency })}
                </Label>
                <Input
                    icon={Banknote}
                    id={`${idPrefix}-fixed`}
                    inputMode="decimal"
                    className="w-32"
                    placeholder="0.00"
                    value={fixed}
                    onChange={(e) => onFixed(e.target.value)}
                />
                <InputError message={errors.fixed} />
            </div>
        </>
    );
}

function StartsField({
    name,
    later,
    effectiveAt,
    onLater,
    onEffectiveAt,
    error,
}: {
    name: string;
    later: boolean;
    effectiveAt: string;
    onLater: (later: boolean) => void;
    onEffectiveAt: (value: string) => void;
    error?: string;
}) {
    const { t } = useTrans();

    return (
        <fieldset className="space-y-2">
            <legend className="text-sm font-medium">
                {t('backoffice.payment_methods.when')}
            </legend>
            <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                <label className="flex items-center gap-2">
                    <input
                        type="radio"
                        name={name}
                        checked={!later}
                        onChange={() => onLater(false)}
                    />
                    {t('backoffice.payment_methods.now')}
                </label>
                <label className="flex items-center gap-2">
                    <input
                        type="radio"
                        name={name}
                        checked={later}
                        onChange={() => onLater(true)}
                    />
                    {t('backoffice.payment_methods.later')}
                </label>
            </div>
            {later && (
                <DateTimePicker
                    id={`${name}-at`}
                    value={effectiveAt}
                    onChange={onEffectiveAt}
                    min={todayDay()}
                    invalid={error !== undefined}
                    className="max-w-md"
                />
            )}
            <InputError message={error} />
        </fieldset>
    );
}

function RuleForm({
    onSubmit,
    processing,
    label,
    children,
}: {
    onSubmit: (event: FormEvent) => void;
    processing: boolean;
    label: string;
    children: ReactNode;
}) {
    const { t } = useTrans();

    return (
        <form onSubmit={onSubmit} className="space-y-4 border-t pt-4">
            {children}
            <p className="text-xs text-muted-foreground">
                {t('backoffice.payment_methods.clear_hint')}
            </p>
            <Button type="submit" disabled={processing}>
                {processing && <Spinner />}
                {label}
            </Button>
        </form>
    );
}

function PriceForm({
    methodId,
    saleCurrencies,
}: {
    methodId: string;
    saleCurrencies: string[];
}) {
    const { t } = useTrans();
    const form = useForm({
        currency: saleCurrencies[0],
        type: 'surcharge',
        percent: '',
        fixed: '',
        later: false,
        effective_at: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            currency: data.currency,
            type: data.type,
            percent: data.percent.trim() === '' ? null : data.percent.trim(),
            fixed: data.fixed.trim() === '' ? null : data.fixed.trim(),
            effective_at:
                data.later && data.effective_at !== ''
                    ? data.effective_at
                    : null,
        }));
        form.post(paymentMethodRoutes.prices.store.url(methodId), {
            preserveScroll: true,
            onSuccess: () =>
                form.reset('percent', 'fixed', 'later', 'effective_at'),
        });
    };

    return (
        <RuleForm
            onSubmit={submit}
            processing={form.processing}
            label={t('backoffice.payment_methods.save_price')}
        >
            <div className="flex flex-wrap items-start gap-x-6 gap-y-4">
                <CurrencySelect
                    id="price-currency"
                    label={t('backoffice.payment_methods.sale_currency')}
                    value={form.data.currency}
                    options={saleCurrencies}
                    onChange={(value) => form.setData('currency', value)}
                    error={errors.currency}
                />
                <div className="grid gap-2">
                    <Label htmlFor="price-type">
                        {t('backoffice.payment_methods.type')}
                    </Label>
                    <Select
                        value={form.data.type}
                        onValueChange={(value) => form.setData('type', value)}
                    >
                        <SelectTrigger id="price-type" className="w-36">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="surcharge">
                                {t('backoffice.payment_methods.surcharge')}
                            </SelectItem>
                            <SelectItem value="discount">
                                {t('backoffice.payment_methods.discount')}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError message={errors.type} />
                </div>
                <AmountFields
                    idPrefix="price"
                    currency={form.data.currency}
                    percent={form.data.percent}
                    fixed={form.data.fixed}
                    onPercent={(value) => form.setData('percent', value)}
                    onFixed={(value) => form.setData('fixed', value)}
                    errors={errors}
                />
            </div>
            <StartsField
                name="price-when"
                later={form.data.later}
                effectiveAt={form.data.effective_at}
                onLater={(later) => form.setData('later', later)}
                onEffectiveAt={(value) => form.setData('effective_at', value)}
                error={errors.effective_at}
            />
        </RuleForm>
    );
}

function FeeForm({
    methodId,
    currencies,
    imtt,
}: {
    methodId: string;
    currencies: string[];
    imtt: Record<string, string>;
}) {
    const { t } = useTrans();
    const form = useForm({
        currency: currencies[0],
        percent: '',
        fixed: '',
        business_bears_imtt: false,
        later: false,
        effective_at: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const imttRate = imtt[form.data.currency] as string | undefined;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            currency: data.currency,
            percent: data.percent.trim() === '' ? null : data.percent.trim(),
            fixed: data.fixed.trim() === '' ? null : data.fixed.trim(),
            business_bears_imtt:
                imttRate !== undefined && data.business_bears_imtt,
            effective_at:
                data.later && data.effective_at !== ''
                    ? data.effective_at
                    : null,
        }));
        form.post(paymentMethodRoutes.fees.store.url(methodId), {
            preserveScroll: true,
            onSuccess: () =>
                form.reset(
                    'percent',
                    'fixed',
                    'business_bears_imtt',
                    'later',
                    'effective_at',
                ),
        });
    };

    return (
        <RuleForm
            onSubmit={submit}
            processing={form.processing}
            label={t('backoffice.payment_methods.save_fee')}
        >
            <div className="flex flex-wrap items-start gap-x-6 gap-y-4">
                <CurrencySelect
                    id="fee-currency"
                    label={t('backoffice.payment_methods.payment_currency')}
                    value={form.data.currency}
                    options={currencies}
                    onChange={(value) => form.setData('currency', value)}
                    error={errors.currency}
                />
                <AmountFields
                    idPrefix="fee"
                    currency={form.data.currency}
                    percent={form.data.percent}
                    fixed={form.data.fixed}
                    onPercent={(value) => form.setData('percent', value)}
                    onFixed={(value) => form.setData('fixed', value)}
                    errors={errors}
                />
            </div>
            {imttRate === undefined ? (
                <p className="text-sm text-muted-foreground">
                    {t('backoffice.payment_methods.no_imtt', {
                        currency: form.data.currency,
                    })}
                </p>
            ) : (
                <div className="flex items-center gap-2">
                    <Checkbox
                        id="fee-imtt"
                        checked={form.data.business_bears_imtt}
                        onCheckedChange={(checked) =>
                            form.setData(
                                'business_bears_imtt',
                                checked === true,
                            )
                        }
                    />
                    <Label htmlFor="fee-imtt">
                        {t('backoffice.payment_methods.bears_imtt', {
                            rate: imttRate,
                        })}
                    </Label>
                </div>
            )}
            <InputError message={errors.method} />
            <StartsField
                name="fee-when"
                later={form.data.later}
                effectiveAt={form.data.effective_at}
                onLater={(later) => form.setData('later', later)}
                onEffectiveAt={(value) => form.setData('effective_at', value)}
                error={errors.effective_at}
            />
        </RuleForm>
    );
}

PaymentMethod.layout = {
    breadcrumbs: [{ title: 'backoffice.payment_methods.title', href: index() }],
};
