import { Head, Link, useForm } from '@inertiajs/react';
import { CreditCard } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import {
    ruleValue,
    type FeeRule,
    type PaymentMethodItem,
    type PriceRule,
} from '@/lib/payment-rules';
import { index, show, store } from '@/routes/business/payment-methods';

type Method = PaymentMethodItem & {
    prices: PriceRule[];
    fees: FeeRule[];
};

type Props = {
    currencies: string[];
    saleCurrencies: string[];
    methods: Method[];
};

/**
 * PAY-01, PAY-05 to PAY-09, ADR 0019: the payment methods a business takes,
 * with what each can do and the prices and fees in force. Each method opens
 * its own page for settings, prices and fees.
 */
export default function PaymentMethods({
    currencies,
    saleCurrencies,
    methods,
}: Props) {
    const { t } = useTrans();
    const active = methods.filter((method) => !method.archived);
    const archived = methods.filter((method) => method.archived);

    return (
        <>
            <Head title={t('backoffice.payment_methods.title')} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('backoffice.payment_methods.title')}
                    description={t('backoffice.payment_methods.description')}
                />

                <Card data-test="payment-methods">
                    <CardContent className="divide-y p-0">
                        {active.map((method) => (
                            <MethodRow key={method.id} method={method} />
                        ))}
                    </CardContent>
                </Card>

                <AddMethodForm
                    currencies={currencies}
                    saleCurrencies={saleCurrencies}
                />

                {archived.length > 0 && (
                    <Card data-test="payment-methods-archived">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.payment_methods.archived')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="divide-y p-0">
                            {archived.map((method) => (
                                <MethodRow key={method.id} method={method} />
                            ))}
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

function MethodRow({ method }: { method: Method }) {
    const { t } = useTrans();
    const rules = [
        ...method.prices.map((price) =>
            t(`backoffice.payment_methods.${price.type}_value`, {
                value: ruleValue(price.percent, price.fixed) ?? '',
                currency: price.currency,
            }),
        ),
        ...method.fees.map((fee) => {
            const value = ruleValue(fee.percent, fee.fixed);
            const imtt = fee.business_bears_imtt
                ? t('backoffice.payment_methods.plus_imtt')
                : null;

            return t('backoffice.payment_methods.fee_value', {
                value: [value, imtt].filter(Boolean).join(' '),
                currency: fee.currency,
            });
        }),
    ];

    return (
        <Link
            href={show(method.id)}
            className="flex flex-wrap items-center gap-x-4 gap-y-1 px-6 py-4 hover:bg-muted/50"
        >
            <span className="w-40 font-medium">{method.name}</span>
            <Badge variant={method.enabled ? 'secondary' : 'outline'}>
                {method.enabled
                    ? t('backoffice.payment_methods.on')
                    : t('backoffice.payment_methods.off')}
            </Badge>
            <span className="text-sm text-muted-foreground">
                {t(`backoffice.payment_methods.kinds.${method.kind}`)}
            </span>
            <span className="text-sm tabular-nums">
                {method.currencies.join(', ')}
            </span>
            {method.gives_change && (
                <span className="text-xs text-muted-foreground">
                    {t('backoffice.payment_methods.gives_change')}
                </span>
            )}
            {method.needs_reference && (
                <span className="text-xs text-muted-foreground">
                    {t('backoffice.payment_methods.asks_reference')}
                </span>
            )}
            <span className="ml-auto text-sm text-muted-foreground">
                {rules.length === 0
                    ? t('backoffice.payment_methods.no_rules')
                    : rules.join(' · ')}
            </span>
        </Link>
    );
}

function AddMethodForm({
    currencies,
    saleCurrencies,
}: {
    currencies: string[];
    saleCurrencies: string[];
}) {
    const { t } = useTrans();
    const form = useForm({
        name: '',
        currencies: saleCurrencies,
        needs_reference: false,
    });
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
        form.post(store.url(), { preserveScroll: true });
    };

    return (
        <Card data-test="payment-methods-add">
            <CardHeader>
                <CardTitle>{t('backoffice.payment_methods.add')}</CardTitle>
                <CardDescription>
                    {t('backoffice.payment_methods.add_hint')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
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
                                        id={`new-method-${currency}`}
                                        checked={form.data.currencies.includes(
                                            currency,
                                        )}
                                        onCheckedChange={(checked) =>
                                            toggle(currency, checked === true)
                                        }
                                    />
                                    <Label htmlFor={`new-method-${currency}`}>
                                        {currency}
                                    </Label>
                                </div>
                            ))}
                        </div>
                        <InputError message={errors.currencies} />
                    </fieldset>

                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="new-method-reference"
                            checked={form.data.needs_reference}
                            onCheckedChange={(checked) =>
                                form.setData(
                                    'needs_reference',
                                    checked === true,
                                )
                            }
                        />
                        <Label htmlFor="new-method-reference">
                            {t('backoffice.payment_methods.needs_reference')}
                        </Label>
                    </div>

                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {t('backoffice.payment_methods.add_button')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

PaymentMethods.layout = {
    breadcrumbs: [{ title: 'backoffice.payment_methods.title', href: index() }],
};
