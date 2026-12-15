import { Head, Link, useForm } from '@inertiajs/react';
import { Coins, Ruler, Scale, Wallet } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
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
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { update as updatePricing } from '@/routes/business/pricing';
import { index, update } from '@/routes/business/currencies';
import { index as exchangeRates } from '@/routes/business/exchange-rates';

type Rounding = 'nearest' | 'up' | 'down';
type PricingMode = 'fixed' | 'derived';

type Currency = {
    code: string;
    enabled: boolean;
    is_base: boolean;
    priced_in: boolean;
    /** A decimal string such as "0.50"; never a float. */
    smallest_cash: string | null;
    /** CUR-05: worked-out prices are rounded to it; null for the cent. */
    price_step: string | null;
    price_rounding: Rounding;
    /** SHF-04: notes and coins counted at a cash-up, largest first. */
    denominations: string[];
    /** SHF-06: a difference above this needs approval. */
    variance_threshold: string | null;
};

const ROUNDINGS: Rounding[] = ['nearest', 'up', 'down'];

/**
 * CUR-01, CUR-04, CUR-05 (ADR 0014, ADR 0018): the currencies on offer,
 * the smallest cash in each, the step worked-out prices are rounded to,
 * and whether prices in other currencies are typed or worked out.
 */
export default function Currencies({
    currencies,
    pricingMode,
}: {
    currencies: Currency[];
    pricingMode: PricingMode;
}) {
    const { t } = useTrans();
    const { can } = usePermissions();
    const base = currencies.find((currency) => currency.is_base)?.code ?? '';

    return (
        <>
            <Head title={t('backoffice.currencies.title')} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('backoffice.currencies.title')}
                    description={t('backoffice.currencies.description')}
                />

                <PricingModeCard mode={pricingMode} base={base} />

                {currencies.map((currency) => (
                    <CurrencyRow
                        key={currency.code}
                        currency={currency}
                        derived={pricingMode === 'derived'}
                    />
                ))}

                <p className="text-sm text-muted-foreground">
                    {can('rates.manage') ? (
                        <Link
                            href={exchangeRates()}
                            className="underline underline-offset-4"
                        >
                            {t('backoffice.currencies.rates_link')}
                        </Link>
                    ) : (
                        t('backoffice.currencies.rates_link')
                    )}
                </p>
            </div>
        </>
    );
}

function PricingModeCard({ mode, base }: { mode: PricingMode; base: string }) {
    const { t } = useTrans();
    const form = useForm({ mode });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(updatePricing.url(), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <Card data-test="pricing-mode">
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    <div className="font-medium">
                        {t('backoffice.currencies.pricing.title')}
                    </div>

                    <div className="space-y-3" role="radiogroup">
                        {(['fixed', 'derived'] as const).map((value) => (
                            <label
                                key={value}
                                className="flex cursor-pointer items-start gap-3"
                            >
                                <input
                                    type="radio"
                                    name="mode"
                                    value={value}
                                    className="mt-1"
                                    checked={form.data.mode === value}
                                    onChange={() => form.setData('mode', value)}
                                />
                                <span className="text-sm">
                                    <span className="font-medium">
                                        {t(
                                            `backoffice.currencies.pricing.${value}`,
                                            { currency: base },
                                        )}
                                    </span>
                                    <span className="block text-muted-foreground">
                                        {t(
                                            `backoffice.currencies.pricing.${value}_hint`,
                                            { currency: base },
                                        )}
                                    </span>
                                </span>
                            </label>
                        ))}
                    </div>

                    <InputError message={form.errors.mode} />

                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing || !form.isDirty}
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.common.save')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

function CurrencyRow({
    currency,
    derived,
}: {
    currency: Currency;
    derived: boolean;
}) {
    const { t } = useTrans();
    const form = useForm({
        enabled: currency.enabled,
        priced_in: currency.priced_in,
        smallest_cash: currency.smallest_cash ?? '',
        price_step: currency.price_step ?? '',
        price_rounding: currency.price_rounding,
        denominations: currency.denominations.join(', '),
        variance_threshold: currency.variance_threshold ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const id = currency.code.toLowerCase();
    const showsStep = derived && !currency.is_base;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => {
            const { price_step, price_rounding, denominations, ...rest } = data;
            const blankToNull = (value: string): string | null =>
                value.trim() === '' ? null : value.trim();

            return {
                ...rest,
                smallest_cash: blankToNull(rest.smallest_cash),
                variance_threshold: blankToNull(rest.variance_threshold),
                denominations: denominations
                    .split(',')
                    .map((value) => value.trim())
                    .filter((value) => value !== ''),
                // The main currency has no step (its prices are typed).
                ...(currency.is_base
                    ? {}
                    : { price_step: blankToNull(price_step), price_rounding }),
            };
        });
        form.put(update.url(currency.code), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <Card data-test={`currency-${currency.code}`}>
            <CardContent>
                <form
                    onSubmit={submit}
                    className="flex flex-wrap items-end gap-x-8 gap-y-4"
                >
                    <div className="flex w-24 items-center gap-2 self-center">
                        <span className="font-mono text-lg font-semibold">
                            {currency.code}
                        </span>
                        {currency.is_base && (
                            <Badge variant="secondary">
                                {t('backoffice.currencies.main')}
                            </Badge>
                        )}
                    </div>

                    <div className="flex items-center gap-2 self-center">
                        <Checkbox
                            id={`${id}-enabled`}
                            checked={form.data.enabled}
                            disabled={currency.is_base}
                            onCheckedChange={(checked) =>
                                form.setData('enabled', checked === true)
                            }
                        />
                        <Label htmlFor={`${id}-enabled`}>
                            {t('backoffice.currencies.accepted')}
                        </Label>
                    </div>

                    <div className="flex items-center gap-2 self-center">
                        <Checkbox
                            id={`${id}-priced`}
                            checked={form.data.priced_in}
                            disabled={currency.is_base || !form.data.enabled}
                            onCheckedChange={(checked) =>
                                form.setData('priced_in', checked === true)
                            }
                        />
                        <Label htmlFor={`${id}-priced`}>
                            {t('backoffice.currencies.priced_in')}
                        </Label>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor={`${id}-cash`}>
                            {t('backoffice.currencies.smallest_cash')}
                        </Label>
                        <Input
                            icon={Coins}
                            id={`${id}-cash`}
                            inputMode="decimal"
                            className="w-32"
                            disabled={!form.data.enabled}
                            placeholder={t('backoffice.currencies.no_cash')}
                            value={form.data.smallest_cash}
                            onChange={(e) =>
                                form.setData('smallest_cash', e.target.value)
                            }
                        />
                    </div>

                    {showsStep && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`${id}-step`}>
                                    {t('backoffice.currencies.price_step')}
                                </Label>
                                <Input
                                    icon={Ruler}
                                    id={`${id}-step`}
                                    inputMode="decimal"
                                    className="w-32"
                                    disabled={
                                        !form.data.enabled ||
                                        !form.data.priced_in
                                    }
                                    placeholder={t(
                                        'backoffice.currencies.no_step',
                                    )}
                                    value={form.data.price_step}
                                    onChange={(e) =>
                                        form.setData(
                                            'price_step',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor={`${id}-rounding`}>
                                    {t('backoffice.currencies.price_rounding')}
                                </Label>
                                <Select
                                    value={form.data.price_rounding}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'price_rounding',
                                            value as Rounding,
                                        )
                                    }
                                    disabled={
                                        !form.data.enabled ||
                                        !form.data.priced_in
                                    }
                                >
                                    <SelectTrigger
                                        id={`${id}-rounding`}
                                        className="w-40"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {ROUNDINGS.map((rounding) => (
                                            <SelectItem
                                                key={rounding}
                                                value={rounding}
                                            >
                                                {t(
                                                    `backoffice.currencies.rounding.${rounding}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </>
                    )}

                    {form.data.smallest_cash.trim() !== '' && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`${id}-denominations`}>
                                    {t('backoffice.currencies.denominations')}
                                </Label>
                                <Input
                                    icon={Wallet}
                                    id={`${id}-denominations`}
                                    inputMode="decimal"
                                    className="w-full sm:w-72"
                                    disabled={!form.data.enabled}
                                    aria-describedby={`${id}-denominations-hint`}
                                    value={form.data.denominations}
                                    onChange={(e) =>
                                        form.setData(
                                            'denominations',
                                            e.target.value,
                                        )
                                    }
                                />
                                <p
                                    id={`${id}-denominations-hint`}
                                    className="max-w-72 text-xs text-muted-foreground"
                                >
                                    {t(
                                        'backoffice.currencies.denominations_hint',
                                    )}
                                </p>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor={`${id}-threshold`}>
                                    {t(
                                        'backoffice.currencies.variance_threshold',
                                    )}
                                </Label>
                                <Input
                                    icon={Scale}
                                    id={`${id}-threshold`}
                                    inputMode="decimal"
                                    className="w-32"
                                    disabled={!form.data.enabled}
                                    aria-describedby={`${id}-threshold-hint`}
                                    value={form.data.variance_threshold}
                                    onChange={(e) =>
                                        form.setData(
                                            'variance_threshold',
                                            e.target.value,
                                        )
                                    }
                                />
                                <p
                                    id={`${id}-threshold-hint`}
                                    className="max-w-56 text-xs text-muted-foreground"
                                >
                                    {t(
                                        'backoffice.currencies.variance_threshold_hint',
                                    )}
                                </p>
                            </div>
                        </>
                    )}

                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing || !form.isDirty}
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.common.save')}
                    </Button>

                    <div className="basis-full">
                        <InputError message={errors.smallest_cash} />
                        <InputError message={errors.price_step} />
                        <InputError message={errors.price_rounding} />
                        {Object.entries(errors)
                            .filter(([key]) => key.startsWith('denominations'))
                            .map(([key, message]) => (
                                <InputError key={key} message={message} />
                            ))}
                        <InputError message={errors.variance_threshold} />
                        <InputError message={errors.currency} />
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

Currencies.layout = {
    breadcrumbs: [{ title: 'backoffice.currencies.title', href: index() }],
};
