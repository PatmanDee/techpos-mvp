import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ExpenseCategorySelect } from '@/components/expense-category-select';
import type { ExpenseCategoryOption } from '@/components/expense-category-select';
import { ExpenseDuplicateWarning } from '@/components/expense-duplicate-warning';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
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
import { uuidv7 } from '@/lib/uuid';
import expenses from '@/routes/business/expenses';

type Option = { value: string; label: string };

type Props = {
    stores: { id: string; name: string }[];
    categories: ExpenseCategoryOption[];
    currencies: string[];
    methods: Option[];
    today: string;
};

type Data = {
    key: string;
    store_id: string | null;
    category: string;
    currency: string;
    amount: string;
    method: string;
    spent_on: string | null;
    note: string;
    photo: File | null;
    confirmed: boolean;
};

const WHOLE_BUSINESS = 'business';

/**
 * EXP-01, ADR 0035: an expense paid outside the till. The form makes its
 * own id, so sending it twice saves it once. A likely duplicate is a
 * warning: the same button then saves it anyway.
 */
export default function ExpenseForm({
    stores,
    categories,
    currencies,
    methods,
    today,
}: Props) {
    const { t } = useTrans();
    const [key] = useState(() => uuidv7());
    const form = useForm<Data>({
        key,
        store_id: stores.length === 1 ? stores[0].id : null,
        category: '',
        currency: currencies[0] ?? '',
        amount: '',
        method: methods[0]?.value ?? '',
        spent_on: today,
        note: '',
        photo: null,
        confirmed: false,
    });
    // `duplicate` is an answer about the whole form, not a field of it.
    const duplicate = (form.errors as Record<string, string | undefined>)
        .duplicate;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            confirmed: duplicate !== undefined,
        }));
        form.post(expenses.store.url(), { preserveScroll: true });
    };

    // A changed field makes it another question, so the warning goes too.
    const change = <K extends keyof Data>(field: K, value: Data[K]): void => {
        form.setData((data) => ({ ...data, [field]: value }));
        form.clearErrors(field, 'duplicate' as keyof Data);
    };

    const pick = (
        field: 'currency' | 'method' | 'store_id',
        label: string,
        value: string,
        options: Option[],
        onChange: (value: string) => void,
    ) => (
        <div className="grid content-start gap-2">
            <Label htmlFor={`expense-${field}`}>{label}</Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger
                    id={`expense-${field}`}
                    className="w-full"
                    aria-invalid={form.errors[field] !== undefined}
                    data-test={`expense-${field}`}
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            {field === 'store_id' && (
                <Hint>{t('backoffice.expenses.form.shop_hint')}</Hint>
            )}
            <InputError message={form.errors[field]} />
        </div>
    );

    return (
        <>
            <Head title={t('backoffice.expenses.form.title')} />

            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <Heading
                    title={t('backoffice.expenses.form.title')}
                    description={t('backoffice.expenses.form.description')}
                />

                <Card>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="expense-category">
                                {t('backoffice.expenses.form.category')}
                            </Label>
                            <ExpenseCategorySelect
                                id="expense-category"
                                value={form.data.category}
                                categories={categories}
                                invalid={form.errors.category !== undefined}
                                onChange={(value) => change('category', value)}
                            />
                            {form.data.category === 'stock_related' && (
                                <Hint>
                                    {t('backoffice.expenses.form.stock_hint')}
                                </Hint>
                            )}
                            <InputError message={form.errors.category} />
                        </div>

                        {pick(
                            'store_id',
                            t('backoffice.expenses.form.shop'),
                            form.data.store_id ?? WHOLE_BUSINESS,
                            [
                                ...stores.map((store) => ({
                                    value: store.id,
                                    label: store.name,
                                })),
                                {
                                    value: WHOLE_BUSINESS,
                                    label: t(
                                        'backoffice.expenses.whole_business',
                                    ),
                                },
                            ],
                            (value) =>
                                change(
                                    'store_id',
                                    value === WHOLE_BUSINESS ? null : value,
                                ),
                        )}

                        <div className="grid content-start gap-2">
                            <Label htmlFor="expense-amount">
                                {t('backoffice.expenses.form.amount')}
                            </Label>
                            <Input
                                id="expense-amount"
                                inputMode="decimal"
                                autoComplete="off"
                                value={form.data.amount}
                                onChange={(e) =>
                                    change('amount', e.target.value)
                                }
                                aria-invalid={form.errors.amount !== undefined}
                                data-test="expense-amount"
                            />
                            <InputError message={form.errors.amount} />
                        </div>

                        {pick(
                            'currency',
                            t('backoffice.expenses.form.currency'),
                            form.data.currency,
                            currencies.map((currency) => ({
                                value: currency,
                                label: currency,
                            })),
                            (value) => change('currency', value),
                        )}

                        {pick(
                            'method',
                            t('backoffice.expenses.form.method'),
                            form.data.method,
                            methods,
                            (value) => change('method', value),
                        )}

                        <div className="grid content-start gap-2">
                            <Label htmlFor="expense-day">
                                {t('backoffice.expenses.form.day')}
                            </Label>
                            <DatePicker
                                id="expense-day"
                                clearable={false}
                                value={form.data.spent_on}
                                max={today}
                                onChange={(day) => change('spent_on', day)}
                                test="expense-day"
                            />
                            <InputError message={form.errors.spent_on} />
                        </div>

                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="expense-note">
                                {t('backoffice.expenses.form.note')}
                            </Label>
                            <Input
                                id="expense-note"
                                autoComplete="off"
                                maxLength={255}
                                value={form.data.note}
                                onChange={(e) => change('note', e.target.value)}
                                aria-invalid={form.errors.note !== undefined}
                                data-test="expense-note"
                            />
                            <InputError message={form.errors.note} />
                        </div>

                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="expense-photo">
                                {t('backoffice.expenses.form.photo')}
                            </Label>
                            <Input
                                id="expense-photo"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                onChange={(e) =>
                                    change('photo', e.target.files?.[0] ?? null)
                                }
                                aria-invalid={form.errors.photo !== undefined}
                                data-test="expense-photo"
                            />
                            <Hint>
                                {t('backoffice.expenses.form.photo_hint')}
                            </Hint>
                            <InputError message={form.errors.photo} />
                        </div>
                    </CardContent>
                </Card>

                <ExpenseDuplicateWarning message={duplicate} />

                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-test="save-expense"
                    >
                        {form.processing && <Spinner />}
                        {t(
                            duplicate === undefined
                                ? 'backoffice.expenses.form.save'
                                : 'backoffice.expenses.form.save_anyway',
                        )}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={expenses.index()}>
                            {t('backoffice.expenses.form.cancel')}
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

ExpenseForm.layout = {
    breadcrumbs: [
        { title: 'backoffice.expenses.title', href: expenses.index() },
        { title: 'backoffice.expenses.form.title', href: expenses.create() },
    ],
};
