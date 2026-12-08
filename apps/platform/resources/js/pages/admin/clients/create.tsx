import { Head, useForm } from '@inertiajs/react';
import { Building2, Hash, Smartphone, Store, User } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { LicenceFields } from '@/components/licence-fields';
import type { AddOnOption, PlanOption } from '@/components/licence-fields';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import clients, { index } from '@/routes/admin/clients';

/** Field icons (vertical form with icons). */
const CLIENT_FIELD_ICONS = {
    business_name: Building2,
    trading_name: Store,
    owner_name: User,
    owner_phone: Smartphone,
    shop_name: Store,
    shop_code: Hash,
} as const;

type Props = {
    businessTypes: { value: string; label: string }[];
    plans: PlanOption[];
    addOns: AddOnOption[];
    defaults: {
        plan_id: string;
        starts_on: string;
        ends_on: string | null;
        grace_days: number;
        is_trial: boolean;
    };
};

export default function CreateClient({
    businessTypes,
    plans,
    addOns,
    defaults,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        business_name: '',
        trading_name: '',
        business_type: 'general',
        owner_name: '',
        owner_phone: '',
        shop_name: '',
        shop_code: '',
        // The licence (ADR 0016), filled in with the default trial.
        plan_id: defaults.plan_id,
        add_ons: [] as string[],
        starts_on: defaults.starts_on,
        ends_on: defaults.ends_on ?? '',
        grace_days: String(defaults.grace_days),
        is_trial: defaults.is_trial,
    });
    const { data, setData, errors, processing } = form;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(clients.store.url());
    };

    const field = (
        name:
            | 'business_name'
            | 'trading_name'
            | 'owner_name'
            | 'owner_phone'
            | 'shop_name'
            | 'shop_code',
        label: string,
        extra: { placeholder?: string; type?: string; upper?: boolean } = {},
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={name}>{label}</Label>
            <Input
                icon={CLIENT_FIELD_ICONS[name]}
                id={name}
                type={extra.type ?? 'text'}
                value={data[name]}
                placeholder={extra.placeholder}
                onChange={(e) =>
                    setData(
                        name,
                        extra.upper
                            ? e.target.value.toUpperCase()
                            : e.target.value,
                    )
                }
            />
            <InputError message={errors[name]} />
        </div>
    );

    return (
        <>
            <Head title={t('admin.create.title')} />

            <form
                onSubmit={submit}
                className="w-full max-w-3xl space-y-6 px-4 py-6"
            >
                <Heading
                    title={t('admin.create.title')}
                    description={t('admin.create.description')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.create.business')}</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        {field(
                            'business_name',
                            t('admin.create.business_name'),
                        )}
                        {field('trading_name', t('admin.create.trading_name'))}
                        <div className="grid gap-2">
                            <Label htmlFor="business_type">
                                {t('admin.create.business_type')}
                            </Label>
                            <Select
                                value={data.business_type}
                                onValueChange={(value) =>
                                    setData('business_type', value)
                                }
                            >
                                <SelectTrigger
                                    id="business_type"
                                    className="w-full sm:w-60"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {businessTypes.map((type) => (
                                        <SelectItem
                                            key={type.value}
                                            value={type.value}
                                        >
                                            {type.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.create.owner')}</CardTitle>
                        <CardDescription>
                            {t('admin.create.owner_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        {field('owner_name', t('admin.create.owner_name'))}
                        {field('owner_phone', t('admin.create.owner_phone'), {
                            type: 'tel',
                            placeholder: '0772 123 456',
                        })}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.create.shop')}</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-3">
                        <div className="grid gap-6 sm:grid-cols-2">
                            {field('shop_name', t('admin.create.shop_name'))}
                            {field('shop_code', t('admin.create.shop_code'), {
                                placeholder: 'HRE1',
                                upper: true,
                            })}
                        </div>
                        <Hint>{t('admin.create.shop_code_hint')}</Hint>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.create.licence')}</CardTitle>
                        <CardDescription>
                            {t('admin.create.licence_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <Hint>{t('admin.create.licence_terms')}</Hint>
                        <LicenceFields
                            plans={plans}
                            addOns={addOns}
                            value={data}
                            errors={
                                errors as Record<string, string | undefined>
                            }
                            onChange={(key, value) =>
                                setData(key, value as never)
                            }
                        />
                    </CardContent>
                </Card>

                <div className="flex flex-wrap gap-3">
                    <Button
                        type="submit"
                        disabled={processing}
                        data-test="create-client"
                    >
                        {processing && <Spinner />}
                        {t('admin.create.submit')}
                    </Button>
                </div>
            </form>
        </>
    );
}

CreateClient.layout = {
    breadcrumbs: [
        { title: 'admin.clients.title', href: index() },
        { title: 'admin.create.title', href: clients.create() },
    ],
};
