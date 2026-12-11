import { Head, useForm } from '@inertiajs/react';
import { CalendarPlus, Percent } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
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
import { DatePicker } from '@/components/ui/date-picker';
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
import { formatDay } from '@/lib/format';
import imttRateRoutes, { index } from '@/routes/admin/imtt-rates';

type Rates = {
    /** Percentages are decimal strings ("1.5"), never floats. */
    current: string | null;
    history: { rate: string; effective_from: string; in_force: boolean }[];
};

/**
 * PAY-12, spec 6.5, ADR 0019: the national IMTT rates ZimOrbit keeps for
 * every business, and scheduling a change from a future day.
 */
export default function ImttRates({
    currencies,
    rates,
}: {
    currencies: string[];
    rates: Record<string, Rates>;
}) {
    const { t } = useTrans();
    const form = useForm({
        currency: currencies[0],
        rate: '',
        effective_from: '',
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(imttRateRoutes.store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset('rate', 'effective_from'),
        });
    };

    return (
        <>
            <Head title={t('admin.imtt_rates.title')} />

            <div className="w-full max-w-4xl space-y-6 px-4 py-6">
                <div>
                    <Heading
                        title={t('admin.imtt_rates.title')}
                        description={t('admin.imtt_rates.description')}
                    />
                    <Hint className="-mt-3">{t('admin.imtt_rates.hint')}</Hint>
                </div>

                <div className="grid items-start gap-6 md:grid-cols-3">
                    {currencies.map((currency) => {
                        const { current, history } = rates[currency];
                        const inForceAt = history.findIndex(
                            (rate) => rate.in_force,
                        );

                        return (
                            <Card key={currency} data-test={`imtt-${currency}`}>
                                <CardHeader>
                                    <CardTitle>{currency}</CardTitle>
                                    <CardDescription>
                                        {current === null
                                            ? t('admin.imtt_rates.none')
                                            : t('admin.imtt_rates.current', {
                                                  rate: current,
                                              })}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    {history.length === 0 && (
                                        <div className="space-y-3 rounded-md border border-dashed px-3 py-4 text-center text-[0.875rem] text-muted-foreground">
                                            <p>
                                                {t('admin.imtt_rates.no_rates')}
                                            </p>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a href="#schedule">
                                                    <CalendarPlus />
                                                    {t(
                                                        'admin.imtt_rates.schedule_one',
                                                    )}
                                                </a>
                                            </Button>
                                        </div>
                                    )}
                                    <ul className="space-y-2 text-sm">
                                        {history.map((rate, i) => (
                                            <li
                                                key={rate.effective_from}
                                                className="flex items-center justify-between gap-2"
                                            >
                                                <span className="tabular-nums">
                                                    {rate.rate}%{' '}
                                                    <span className="text-muted-foreground">
                                                        {t(
                                                            'admin.imtt_rates.from',
                                                            {
                                                                date: formatDay(
                                                                    rate.effective_from,
                                                                ),
                                                            },
                                                        )}
                                                    </span>
                                                </span>
                                                <Badge
                                                    variant={
                                                        rate.in_force
                                                            ? 'secondary'
                                                            : 'outline'
                                                    }
                                                >
                                                    {rate.in_force
                                                        ? t(
                                                              'admin.imtt_rates.in_force',
                                                          )
                                                        : inForceAt === -1 ||
                                                            i < inForceAt
                                                          ? t(
                                                                'admin.imtt_rates.scheduled',
                                                            )
                                                          : t(
                                                                'admin.imtt_rates.past',
                                                            )}
                                                </Badge>
                                            </li>
                                        ))}
                                    </ul>
                                </CardContent>
                            </Card>
                        );
                    })}
                </div>

                <Card id="schedule" className="scroll-mt-6">
                    <CardHeader>
                        <CardTitle>{t('admin.imtt_rates.schedule')}</CardTitle>
                        <CardDescription>
                            {t('admin.imtt_rates.schedule_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={submit}
                            className="grid items-end gap-4 sm:flex sm:flex-wrap"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="imtt-currency">
                                    {t('admin.imtt_rates.currency')}
                                </Label>
                                <Select
                                    value={form.data.currency}
                                    onValueChange={(value) =>
                                        form.setData('currency', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="imtt-currency"
                                        className="w-full sm:w-28"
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
                                <InputError message={form.errors.currency} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="imtt-rate">
                                    {t('admin.imtt_rates.rate')}
                                </Label>
                                <Input
                                    icon={Percent}
                                    id="imtt-rate"
                                    inputMode="decimal"
                                    className="w-full sm:w-28"
                                    required
                                    value={form.data.rate}
                                    onChange={(e) =>
                                        form.setData('rate', e.target.value)
                                    }
                                />
                                <InputError message={form.errors.rate} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="imtt-from">
                                    {t('admin.imtt_rates.effective_from')}
                                </Label>
                                <DatePicker
                                    id="imtt-from"
                                    value={form.data.effective_from || null}
                                    onChange={(day) =>
                                        form.setData(
                                            'effective_from',
                                            day ?? '',
                                        )
                                    }
                                    clearable={false}
                                />
                                <InputError
                                    message={form.errors.effective_from}
                                />
                            </div>
                            <Button
                                type="submit"
                                disabled={form.processing}
                                className="justify-self-start"
                            >
                                {form.processing && <Spinner />}
                                {t('admin.imtt_rates.save')}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

ImttRates.layout = {
    breadcrumbs: [{ title: 'admin.imtt_rates.title', href: index() }],
};
