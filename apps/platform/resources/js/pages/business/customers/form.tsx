import { Head, Link, useForm } from '@inertiajs/react';
import { FileText, Mail, MapPin, Phone, ReceiptText, User } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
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
import customers from '@/routes/business/customers';

type Customer = {
    id: string;
    name: string;
    phone: string | null;
    email: string | null;
    address: string | null;
    tin: string | null;
    vat_number: string | null;
    notes: string | null;
    customer_group_id: string | null;
    price_level_id: string | null;
    archived: boolean;
};

type Option = { id: string; name: string };

type Props = {
    customer: Customer | null;
    groups: (Option & { archived: boolean })[];
    levels: Option[];
    digits: { tin: number; vat_number: number };
};

const NONE = 'none';

const TEXTAREA =
    'min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-[0.9375rem] shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive';

/**
 * CUS-01, CUS-02, CUS-04, ADR 0031: add or edit a customer. A name and a
 * mobile number are needed. When adding, the customer is asked, in the
 * words shown, whether their details may be kept (needed) and whether they
 * want messages (optional); later changes of mind are recorded on their
 * page, so the history is kept.
 */
export default function CustomerForm({
    customer,
    groups,
    levels,
    digits,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        name: customer?.name ?? '',
        phone: customer?.phone ?? '',
        email: customer?.email ?? '',
        address: customer?.address ?? '',
        tin: customer?.tin ?? '',
        vat_number: customer?.vat_number ?? '',
        notes: customer?.notes ?? '',
        customer_group_id: customer?.customer_group_id ?? null,
        price_level_id: customer?.price_level_id ?? null,
        consents_details: false,
        consents_messages: false,
    });
    const title = customer
        ? t('backoffice.customers.form.edit_title', { name: customer.name })
        : t('backoffice.customers.form.add_title');
    const activeGroups = groups.filter(
        (group) => !group.archived || group.id === customer?.customer_group_id,
    );

    const submit = (event: FormEvent): void => {
        event.preventDefault();

        if (customer) {
            form.put(customers.update.url(customer.id));
        } else {
            form.post(customers.store.url());
        }
    };

    const text = (
        key: 'name' | 'phone' | 'email' | 'tin' | 'vat_number',
        label: string,
        icon: typeof User,
        extra: {
            type?: string;
            inputMode?: 'numeric' | 'tel' | 'email';
            placeholder?: string;
            required?: boolean;
            hint?: string;
        } = {},
    ) => (
        <div className="grid content-start gap-2">
            <Label htmlFor={`customer-${key}`}>{label}</Label>
            <Input
                icon={icon}
                id={`customer-${key}`}
                type={extra.type ?? 'text'}
                inputMode={extra.inputMode}
                placeholder={extra.placeholder}
                required={extra.required}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                aria-invalid={form.errors[key] !== undefined}
                data-test={`customer-${key}`}
            />
            {extra.hint && <Hint>{extra.hint}</Hint>}
            <InputError message={form.errors[key]} />
        </div>
    );

    const consent = (
        key: 'consents_details' | 'consents_messages',
        hint: string,
    ) => (
        <div className="grid gap-1.5">
            <div className="flex items-start gap-3">
                <Checkbox
                    id={`customer-${key}`}
                    checked={form.data[key]}
                    onCheckedChange={(checked) =>
                        form.setData(key, checked === true)
                    }
                    aria-invalid={form.errors[key] !== undefined}
                    data-test={`customer-${key}`}
                    className="mt-0.5"
                />
                <Label
                    htmlFor={`customer-${key}`}
                    className="leading-snug font-medium"
                >
                    “{t(`backoffice.customers.form.${key}`)}”
                </Label>
            </div>
            <Hint className="pl-7">{hint}</Hint>
            <InputError message={form.errors[key]} className="pl-7" />
        </div>
    );

    return (
        <>
            <Head title={title} />

            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <Heading
                    title={title}
                    description={t('backoffice.customers.form.description')}
                />

                {customer?.archived && (
                    <p className="rounded-md border border-warning/40 bg-warning/10 px-4 py-3 text-[0.9375rem]">
                        {t('backoffice.customers.form.archived')}
                    </p>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.customers.form.details')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        {text(
                            'name',
                            t('backoffice.customers.form.name'),
                            User,
                            {
                                placeholder: t(
                                    'backoffice.customers.form.name_placeholder',
                                ),
                                required: true,
                            },
                        )}
                        {text(
                            'phone',
                            t('backoffice.customers.form.phone'),
                            Phone,
                            {
                                type: 'tel',
                                inputMode: 'tel',
                                required: true,
                                hint: t('backoffice.customers.form.phone_hint'),
                            },
                        )}
                        {text(
                            'email',
                            t('backoffice.customers.form.email'),
                            Mail,
                            { type: 'email', inputMode: 'email' },
                        )}
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="customer-address">
                                <MapPin className="inline size-4 text-muted-foreground" />{' '}
                                {t('backoffice.customers.form.address')}
                            </Label>
                            <textarea
                                id="customer-address"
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
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="customer-notes">
                                {t('backoffice.customers.form.notes')}
                            </Label>
                            <textarea
                                id="customer-notes"
                                rows={2}
                                maxLength={1000}
                                value={form.data.notes}
                                onChange={(e) =>
                                    form.setData('notes', e.target.value)
                                }
                                aria-invalid={form.errors.notes !== undefined}
                                className={TEXTAREA}
                            />
                            <Hint>
                                {t('backoffice.customers.form.notes_hint')}
                            </Hint>
                            <InputError message={form.errors.notes} />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.customers.form.pricing')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="customer-group">
                                {t('backoffice.customers.form.group')}
                            </Label>
                            <Select
                                value={form.data.customer_group_id ?? NONE}
                                onValueChange={(value) =>
                                    form.setData(
                                        'customer_group_id',
                                        value === NONE ? null : value,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="customer-group"
                                    className="w-full"
                                    aria-invalid={
                                        form.errors.customer_group_id !==
                                        undefined
                                    }
                                    data-test="customer-group"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NONE}>
                                        {t(
                                            'backoffice.customers.form.no_group',
                                        )}
                                    </SelectItem>
                                    {activeGroups.map((group) => (
                                        <SelectItem
                                            key={group.id}
                                            value={group.id}
                                        >
                                            {group.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError
                                message={form.errors.customer_group_id}
                            />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="customer-level">
                                {t('backoffice.customers.form.level')}
                            </Label>
                            <Select
                                value={form.data.price_level_id ?? NONE}
                                onValueChange={(value) =>
                                    form.setData(
                                        'price_level_id',
                                        value === NONE ? null : value,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="customer-level"
                                    className="w-full"
                                    aria-invalid={
                                        form.errors.price_level_id !== undefined
                                    }
                                    data-test="customer-level"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NONE}>
                                        {t(
                                            'backoffice.customers.form.level_from_group',
                                        )}
                                    </SelectItem>
                                    {levels.map((level) => (
                                        <SelectItem
                                            key={level.id}
                                            value={level.id}
                                        >
                                            {level.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Hint>
                                {t('backoffice.customers.form.level_hint')}
                            </Hint>
                            <InputError message={form.errors.price_level_id} />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.customers.form.tax_title')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.customers.form.tax_description')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        {text(
                            'tin',
                            t('backoffice.customers.form.tin'),
                            FileText,
                            {
                                inputMode: 'numeric',
                                hint: t('backoffice.customers.form.tin_hint', {
                                    digits: digits.tin,
                                }),
                            },
                        )}
                        {text(
                            'vat_number',
                            t('backoffice.customers.form.vat_number'),
                            ReceiptText,
                            {
                                inputMode: 'numeric',
                                hint: t('backoffice.customers.form.vat_hint', {
                                    digits: digits.vat_number,
                                }),
                            },
                        )}
                    </CardContent>
                </Card>

                {customer === null ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.customers.form.consent_title')}
                            </CardTitle>
                            <CardDescription>
                                {t('backoffice.customers.form.consent_read')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-5">
                            {consent(
                                'consents_details',
                                t(
                                    'backoffice.customers.form.consents_details_hint',
                                ),
                            )}
                            {consent(
                                'consents_messages',
                                t(
                                    'backoffice.customers.form.consents_messages_hint',
                                ),
                            )}
                        </CardContent>
                    </Card>
                ) : (
                    <Hint>{t('backoffice.customers.form.consent_later')}</Hint>
                )}

                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-test="save-customer"
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.customers.form.save')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link
                            href={
                                customer
                                    ? customers.show(customer.id)
                                    : customers.index()
                            }
                        >
                            {t('backoffice.customers.form.cancel')}
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

CustomerForm.layout = {
    breadcrumbs: [
        { title: 'backoffice.customers.title', href: customers.index() },
    ],
};
