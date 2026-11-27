import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { index, update } from '@/routes/business/currencies';

type Currency = {
    code: string;
    enabled: boolean;
    is_base: boolean;
    priced_in: boolean;
    /** A decimal string such as "0.50"; never a float. */
    smallest_cash: string | null;
};

export default function Currencies({ currencies }: { currencies: Currency[] }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.currencies.title')} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('backoffice.currencies.title')}
                    description={t('backoffice.currencies.description')}
                />

                {currencies.map((currency) => (
                    <CurrencyRow key={currency.code} currency={currency} />
                ))}

                <p className="text-sm text-muted-foreground">
                    {t('backoffice.currencies.rates_later')}
                </p>
            </div>
        </>
    );
}

function CurrencyRow({ currency }: { currency: Currency }) {
    const { t } = useTrans();
    const form = useForm({
        enabled: currency.enabled,
        priced_in: currency.priced_in,
        smallest_cash: currency.smallest_cash ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const id = currency.code.toLowerCase();

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            smallest_cash:
                data.smallest_cash === '' ? null : data.smallest_cash,
        }));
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
