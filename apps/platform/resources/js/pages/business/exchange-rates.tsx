import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import type { FormEvent } from 'react';
import { EmptyState } from '@/components/empty-state';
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
import { index as currenciesPage } from '@/routes/business/currencies';
import { index, store } from '@/routes/business/exchange-rates';

type Shop = { id: string; name: string; code: string };

type Props = {
    baseCurrency: string;
    currencies: string[];
    shops: Shop[];
    /** Rates are decimal strings ("26.75"), never floats. */
    current: {
        currency: string;
        shop_id: string | null;
        rate: string;
        since: string;
    }[];
    scheduled: {
        currency: string;
        shop_id: string | null;
        rate: string | null;
        at: string;
    }[];
    history: {
        currency: string;
        shop_id: string | null;
        rate: string | null;
        effective_at: string;
        saved_at: string;
        by: string | null;
    }[];
};

const ALL_SHOPS = 'all';

/**
 * CUR-02, ADR 0018: the shop's exchange rates. One rate per currency for
 * the business, which a shop may override; a rate starts now or at a
 * later Harare time, and is never edited: a new one replaces it.
 */
export default function ExchangeRates({
    baseCurrency,
    currencies,
    shops,
    current,
    scheduled,
    history,
}: Props) {
    const { t } = useTrans();
    const shopName = (id: string | null): string =>
        id === null
            ? t('backoffice.exchange_rates.whole_business')
            : (shops.find((shop) => shop.id === id)?.name ?? '');

    return (
        <>
            <Head title={t('backoffice.exchange_rates.title')} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('backoffice.exchange_rates.title')}
                    description={t('backoffice.exchange_rates.description', {
                        base: baseCurrency,
                    })}
                    hint={t('backoffice.exchange_rates.term', {
                        base: baseCurrency,
                    })}
                />

                <Card data-test="rates-current">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.exchange_rates.current')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {current.length === 0 ? (
                            currencies.length === 0 ? (
                                <EmptyState
                                    icon={ArrowLeftRight}
                                    title={t(
                                        'backoffice.exchange_rates.one_currency',
                                        { base: baseCurrency },
                                    )}
                                    description={t(
                                        'backoffice.exchange_rates.one_currency_hint',
                                    )}
                                    action={
                                        <Button variant="outline" asChild>
                                            <Link href={currenciesPage()}>
                                                {t(
                                                    'backoffice.exchange_rates.to_currencies',
                                                )}
                                            </Link>
                                        </Button>
                                    }
                                    className="py-6"
                                />
                            ) : (
                                <EmptyState
                                    icon={ArrowLeftRight}
                                    title={t('backoffice.exchange_rates.none')}
                                    description={t(
                                        'backoffice.exchange_rates.none_hint',
                                        { base: baseCurrency },
                                    )}
                                    className="py-6"
                                />
                            )
                        ) : (
                            <ul className="space-y-2 text-sm">
                                {current.map((row) => (
                                    <li
                                        key={`${row.currency}-${row.shop_id ?? ALL_SHOPS}`}
                                        className="flex flex-wrap items-baseline gap-x-3"
                                    >
                                        <span className="w-32 text-muted-foreground">
                                            {shopName(row.shop_id)}
                                        </span>
                                        <span className="font-medium tabular-nums">
                                            {t(
                                                'backoffice.exchange_rates.per_base',
                                                {
                                                    rate: row.rate,
                                                    currency: row.currency,
                                                    base: baseCurrency,
                                                },
                                            )}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {t(
                                                'backoffice.exchange_rates.since',
                                                {
                                                    time: formatHarare(
                                                        row.since,
                                                    ),
                                                },
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>

                {currencies.length > 0 && (
                    <SetRateForm
                        baseCurrency={baseCurrency}
                        currencies={currencies}
                        shops={shops}
                    />
                )}

                {scheduled.length > 0 && (
                    <Card data-test="rates-scheduled">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.exchange_rates.scheduled')}
                            </CardTitle>
                            <CardDescription>
                                {t('backoffice.exchange_rates.scheduled_hint')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <ul className="space-y-2 text-sm">
                                {scheduled.map((row) => (
                                    <li
                                        key={`${row.currency}-${row.shop_id ?? ALL_SHOPS}-${row.at}`}
                                        className="flex flex-wrap items-baseline gap-x-3"
                                    >
                                        <span className="w-40 tabular-nums">
                                            {formatHarare(row.at)}
                                        </span>
                                        <span className="w-32 text-muted-foreground">
                                            {shopName(row.shop_id)}
                                        </span>
                                        <span className="font-medium tabular-nums">
                                            {row.rate === null
                                                ? `${row.currency}: ${t('backoffice.exchange_rates.cleared')}`
                                                : t(
                                                      'backoffice.exchange_rates.per_base',
                                                      {
                                                          rate: row.rate,
                                                          currency:
                                                              row.currency,
                                                          base: baseCurrency,
                                                      },
                                                  )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                <Card data-test="rates-history">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.exchange_rates.history')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {history.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('backoffice.exchange_rates.empty_history')}
                            </p>
                        ) : (
                            <ul className="space-y-2 text-sm">
                                {history.map((row, i) => (
                                    <li
                                        key={i}
                                        className="flex flex-wrap items-baseline gap-x-3"
                                    >
                                        <span className="w-32 text-muted-foreground">
                                            {shopName(row.shop_id)}
                                        </span>
                                        <span className="tabular-nums">
                                            {t(
                                                'backoffice.exchange_rates.history_entry',
                                                {
                                                    rate:
                                                        row.rate === null
                                                            ? `${row.currency}: ${t('backoffice.exchange_rates.cleared')}`
                                                            : t(
                                                                  'backoffice.exchange_rates.per_base',
                                                                  {
                                                                      rate: row.rate,
                                                                      currency:
                                                                          row.currency,
                                                                      base: baseCurrency,
                                                                  },
                                                              ),
                                                    time: formatHarare(
                                                        row.effective_at,
                                                    ),
                                                },
                                            )}
                                        </span>
                                        {row.by && (
                                            <span className="text-xs text-muted-foreground">
                                                {t(
                                                    'backoffice.exchange_rates.by',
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

function SetRateForm({
    baseCurrency,
    currencies,
    shops,
}: {
    baseCurrency: string;
    currencies: string[];
    shops: Shop[];
}) {
    const { t } = useTrans();
    const form = useForm({
        currency: currencies[0],
        shop: ALL_SHOPS,
        rate: '',
        later: false,
        effective_at: '',
        confirmed: false,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const send = (confirmed: boolean): void => {
        form.transform((data) => ({
            currency: data.currency,
            store_id: data.shop === ALL_SHOPS ? null : data.shop,
            rate: data.rate.trim() === '' ? null : data.rate.trim(),
            effective_at:
                data.later && data.effective_at !== ''
                    ? data.effective_at
                    : null,
            confirmed,
        }));
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset('rate', 'effective_at', 'later'),
        });
    };

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        send(false);
    };

    return (
        <Card data-test="rates-form">
            <CardHeader>
                <CardTitle>{t('backoffice.exchange_rates.set')}</CardTitle>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    <div className="flex flex-wrap items-end gap-x-6 gap-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="rate-currency">
                                {t('backoffice.exchange_rates.currency')}
                            </Label>
                            <Select
                                value={form.data.currency}
                                onValueChange={(value) =>
                                    form.setData('currency', value)
                                }
                            >
                                <SelectTrigger
                                    id="rate-currency"
                                    className="w-28"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {currencies.map((currency) => (
                                        <SelectItem
                                            key={currency}
                                            value={currency}
                                        >
                                            {currency}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.currency} />
                        </div>

                        {shops.length > 1 && (
                            <div className="grid gap-2">
                                <Label htmlFor="rate-shop">
                                    {t('backoffice.exchange_rates.shop')}
                                </Label>
                                <Select
                                    value={form.data.shop}
                                    onValueChange={(value) =>
                                        form.setData('shop', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="rate-shop"
                                        className="w-48"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL_SHOPS}>
                                            {t(
                                                'backoffice.exchange_rates.whole_business',
                                            )}
                                        </SelectItem>
                                        {shops.map((shop) => (
                                            <SelectItem
                                                key={shop.id}
                                                value={shop.id}
                                            >
                                                {shop.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.store_id} />
                            </div>
                        )}

                        <div className="grid gap-2">
                            <Label htmlFor="rate-value">
                                {t('backoffice.exchange_rates.rate', {
                                    currency: form.data.currency,
                                    base: baseCurrency,
                                })}
                            </Label>
                            <Input
                                icon={ArrowLeftRight}
                                id="rate-value"
                                inputMode="decimal"
                                className="w-40"
                                placeholder={
                                    form.data.shop === ALL_SHOPS
                                        ? '26.75'
                                        : t(
                                              'backoffice.exchange_rates.use_business_rate',
                                          )
                                }
                                value={form.data.rate}
                                onChange={(e) =>
                                    form.setData('rate', e.target.value)
                                }
                            />
                        </div>
                    </div>

                    {form.data.shop !== ALL_SHOPS && (
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'backoffice.exchange_rates.use_business_rate_hint',
                            )}
                        </p>
                    )}
                    <InputError message={errors.rate} />

                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">
                            {t('backoffice.exchange_rates.when')}
                        </legend>
                        <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                            <label className="flex items-center gap-2">
                                <input
                                    type="radio"
                                    name="when"
                                    checked={!form.data.later}
                                    onChange={() =>
                                        form.setData('later', false)
                                    }
                                />
                                {t('backoffice.exchange_rates.now')}
                            </label>
                            <label className="flex items-center gap-2">
                                <input
                                    type="radio"
                                    name="when"
                                    checked={form.data.later}
                                    onChange={() => form.setData('later', true)}
                                />
                                {t('backoffice.exchange_rates.later')}
                            </label>
                        </div>
                        {form.data.later && (
                            <DateTimePicker
                                id="rate-starts"
                                value={form.data.effective_at}
                                onChange={(value) =>
                                    form.setData('effective_at', value)
                                }
                                min={todayDay()}
                                invalid={errors.effective_at !== undefined}
                                className="max-w-md"
                            />
                        )}
                        <InputError message={errors.effective_at} />
                    </fieldset>

                    {errors.confirmed && (
                        <div className="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                            <p>{errors.confirmed}</p>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => send(true)}
                            >
                                {t('backoffice.exchange_rates.confirm')}
                            </Button>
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

ExchangeRates.layout = {
    breadcrumbs: [{ title: 'backoffice.exchange_rates.title', href: index() }],
};
