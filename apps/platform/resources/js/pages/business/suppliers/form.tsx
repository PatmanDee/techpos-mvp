import { Head, Link, useForm } from '@inertiajs/react';
import {
    CalendarClock,
    FileText,
    Mail,
    MapPin,
    MessageCircle,
    Phone,
    Truck,
    User,
} from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import suppliers from '@/routes/business/suppliers';

type Supplier = {
    id: string;
    name: string;
    contact_name: string | null;
    phone: string | null;
    whatsapp: string | null;
    email: string | null;
    address: string | null;
    terms_days: string | null;
    currency: string | null;
    vat_number: string | null;
    note: string | null;
    archived: boolean;
};

type Props = {
    supplier: Supplier | null;
    currencies: string[];
};

const NONE = 'none';

const TEXTAREA =
    'min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-[0.9375rem] shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive';

/**
 * SUP-01, ADR 0028: add or edit a supplier. Only the name is needed; the
 * WhatsApp number is for orders by WhatsApp later (SUP-09).
 */
export default function SupplierForm({ supplier, currencies }: Props) {
    const { t } = useTrans();
    const form = useForm({
        name: supplier?.name ?? '',
        contact_name: supplier?.contact_name ?? '',
        phone: supplier?.phone ?? '',
        whatsapp: supplier?.whatsapp ?? '',
        email: supplier?.email ?? '',
        address: supplier?.address ?? '',
        terms_days: supplier?.terms_days ?? '',
        currency: supplier?.currency ?? (null as string | null),
        vat_number: supplier?.vat_number ?? '',
        note: supplier?.note ?? '',
    });
    const title = supplier
        ? t('backoffice.suppliers.form.edit_title', { name: supplier.name })
        : t('backoffice.suppliers.form.add_title');

    const submit = (event: FormEvent): void => {
        event.preventDefault();

        if (supplier) {
            form.put(suppliers.update.url(supplier.id));
        } else {
            form.post(suppliers.store.url());
        }
    };

    const text = (
        key: Exclude<keyof typeof form.data, 'currency'>,
        label: string,
        icon: typeof User,
        extra: {
            type?: string;
            inputMode?: 'numeric' | 'tel' | 'email';
            placeholder?: string;
            required?: boolean;
        } = {},
    ) => (
        <div className="grid content-start gap-2">
            <Label htmlFor={`supplier-${key}`}>{label}</Label>
            <Input
                icon={icon}
                id={`supplier-${key}`}
                type={extra.type ?? 'text'}
                inputMode={extra.inputMode}
                placeholder={extra.placeholder}
                required={extra.required}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                aria-invalid={form.errors[key] !== undefined}
                data-test={`supplier-${key}`}
            />
            <InputError message={form.errors[key]} />
        </div>
    );

    return (
        <>
            <Head title={title} />

            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <Heading
                    title={title}
                    description={t('backoffice.suppliers.form.description')}
                />

                {supplier?.archived && (
                    <p className="rounded-md border border-warning/40 bg-warning/10 px-4 py-3 text-[0.9375rem]">
                        {t('backoffice.suppliers.form.archived')}
                    </p>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.suppliers.form.details')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        {text(
                            'name',
                            t('backoffice.suppliers.form.name'),
                            Truck,
                            {
                                placeholder: t(
                                    'backoffice.suppliers.form.name_placeholder',
                                ),
                                required: true,
                            },
                        )}
                        {text(
                            'vat_number',
                            t('backoffice.suppliers.form.vat_number'),
                            FileText,
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.suppliers.form.contact')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        {text(
                            'contact_name',
                            t('backoffice.suppliers.form.contact_name'),
                            User,
                        )}
                        {text(
                            'phone',
                            t('backoffice.suppliers.form.phone'),
                            Phone,
                            { type: 'tel', inputMode: 'tel' },
                        )}
                        <div className="grid content-start gap-2">
                            {text(
                                'whatsapp',
                                t('backoffice.suppliers.form.whatsapp'),
                                MessageCircle,
                                { type: 'tel', inputMode: 'tel' },
                            )}
                            <Hint>
                                {t('backoffice.suppliers.form.whatsapp_hint')}
                            </Hint>
                        </div>
                        {text(
                            'email',
                            t('backoffice.suppliers.form.email'),
                            Mail,
                            { type: 'email', inputMode: 'email' },
                        )}
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="supplier-address">
                                <MapPin className="inline size-4 text-muted-foreground" />{' '}
                                {t('backoffice.suppliers.form.address')}
                            </Label>
                            <textarea
                                id="supplier-address"
                                rows={2}
                                maxLength={500}
                                value={form.data.address}
                                onChange={(e) =>
                                    form.setData('address', e.target.value)
                                }
                                aria-invalid={form.errors.address !== undefined}
                                className={TEXTAREA}
                            />
                            <InputError message={form.errors.address} />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.suppliers.form.terms_title')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        <div className="grid content-start gap-2">
                            {text(
                                'terms_days',
                                t('backoffice.suppliers.form.terms_days'),
                                CalendarClock,
                                { inputMode: 'numeric' },
                            )}
                            <Hint>
                                {t('backoffice.suppliers.form.terms_hint')}
                            </Hint>
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="supplier-currency">
                                {t('backoffice.suppliers.form.currency')}
                            </Label>
                            <Select
                                value={form.data.currency ?? NONE}
                                onValueChange={(value) =>
                                    form.setData(
                                        'currency',
                                        value === NONE ? null : value,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="supplier-currency"
                                    className="w-full"
                                    aria-invalid={
                                        form.errors.currency !== undefined
                                    }
                                    data-test="supplier-currency"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NONE}>
                                        {t(
                                            'backoffice.suppliers.form.no_currency',
                                        )}
                                    </SelectItem>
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
                            <Hint>
                                {t('backoffice.suppliers.form.currency_hint')}
                            </Hint>
                            <InputError message={form.errors.currency} />
                        </div>
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="supplier-note">
                                {t('backoffice.suppliers.form.note')}
                            </Label>
                            <textarea
                                id="supplier-note"
                                rows={2}
                                maxLength={1000}
                                value={form.data.note}
                                onChange={(e) =>
                                    form.setData('note', e.target.value)
                                }
                                aria-invalid={form.errors.note !== undefined}
                                className={TEXTAREA}
                            />
                            <InputError message={form.errors.note} />
                        </div>
                    </CardContent>
                </Card>

                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-test="save-supplier"
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.suppliers.form.save')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={suppliers.index()}>
                            {t('backoffice.suppliers.form.cancel')}
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

SupplierForm.layout = {
    breadcrumbs: [
        { title: 'backoffice.suppliers.title', href: suppliers.index() },
    ],
};
