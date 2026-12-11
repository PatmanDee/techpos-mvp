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
import taxRateRoutes, { index } from '@/routes/admin/tax-rates';

type Category = {
    key: string;
    label: string;
    current: string;
    rates: { rate: string; effective_from: string; in_force: boolean }[];
};

/**
 * TAX-03, TAX-06, ADR 0017: the national VAT rates ZimOrbit keeps for every
 * business, and scheduling a change from a future day.
 */
export default function TaxRates({ categories }: { categories: Category[] }) {
    const { t } = useTrans();
    const form = useForm({
        category: 'standard',
        rate: '',
        effective_from: '',
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(taxRateRoutes.store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset('rate', 'effective_from'),
        });
    };

    return (
        <>
            <Head title={t('admin.tax_rates.title')} />

            <div className="w-full max-w-4xl space-y-6 px-4 py-6">
                <div>
                    <Heading
                        title={t('admin.tax_rates.title')}
                        description={t('admin.tax_rates.description')}
                    />
                    <Hint className="-mt-3">{t('admin.tax_rates.hint')}</Hint>
                </div>

                <div className="grid items-start gap-6 md:grid-cols-3">
                    {categories.map((category) => {
                        const inForceAt = category.rates.findIndex(
                            (rate) => rate.in_force,
                        );

                        return (
                            <Card
                                key={category.key}
                                data-test={`tax-${category.key}`}
                            >
                                <CardHeader>
                                    <CardTitle>{category.label}</CardTitle>
                                    <CardDescription>
                                        {t('admin.tax_rates.current', {
                                            rate: category.current,
                                        })}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    {category.rates.length === 0 && (
                                        <div className="space-y-3 rounded-md border border-dashed px-3 py-4 text-center text-[0.875rem] text-muted-foreground">
                                            <p>
                                                {t('admin.tax_rates.no_rates')}
                                            </p>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a href="#schedule">
                                                    <CalendarPlus />
                                                    {t(
                                                        'admin.tax_rates.schedule_one',
                                                    )}
                                                </a>
                                            </Button>
                                        </div>
                                    )}
                                    <ul className="space-y-2 text-sm">
                                        {category.rates.map((rate, i) => (
                                            <li
                                                key={rate.effective_from}
                                                className="flex items-center justify-between gap-2"
                                            >
                                                <span className="tabular-nums">
                                                    {rate.rate}%{' '}
                                                    <span className="text-muted-foreground">
                                                        {t(
                                                            'admin.tax_rates.from',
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
                                                              'admin.tax_rates.in_force',
                                                          )
                                                        : i < inForceAt
                                                          ? t(
                                                                'admin.tax_rates.scheduled',
                                                            )
                                                          : t(
                                                                'admin.tax_rates.past',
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
                        <CardTitle>{t('admin.tax_rates.schedule')}</CardTitle>
                        <CardDescription>
                            {t('admin.tax_rates.schedule_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={submit}
                            className="grid items-end gap-4 sm:flex sm:flex-wrap"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="tax-category">
                                    {t('admin.tax_rates.category')}
                                </Label>
                                <Select
                                    value={form.data.category}
                                    onValueChange={(value) =>
                                        form.setData('category', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="tax-category"
                                        className="w-full sm:w-48"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {categories.map((category) => (
                                            <SelectItem
                                                key={category.key}
                                                value={category.key}
                                            >
                                                {category.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={form.errors.category} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="tax-rate">
                                    {t('admin.tax_rates.rate')}
                                </Label>
                                <Input
                                    icon={Percent}
                                    id="tax-rate"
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
                                <Label htmlFor="tax-from">
                                    {t('admin.tax_rates.effective_from')}
                                </Label>
                                <DatePicker
                                    id="tax-from"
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
                                {t('admin.tax_rates.save')}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

TaxRates.layout = {
    breadcrumbs: [{ title: 'admin.tax_rates.title', href: index() }],
};
