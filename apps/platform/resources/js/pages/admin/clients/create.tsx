import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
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

type Props = { businessTypes: { value: string; label: string }[] };

export default function CreateClient({ businessTypes }: Props) {
    const { t } = useTrans();
    const form = useForm({
        business_name: '',
        trading_name: '',
        business_type: 'general',
        owner_name: '',
        owner_phone: '',
        shop_name: '',
        shop_code: '',
    });
    const { data, setData, errors, processing } = form;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(clients.store.url());
    };

    const field = (
        name: keyof typeof data,
        label: string,
        extra: { placeholder?: string; type?: string; upper?: boolean } = {},
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={name}>{label}</Label>
            <Input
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
                className="w-full max-w-2xl space-y-10 px-4 py-6"
            >
                <Heading
                    title={t('admin.create.title')}
                    description={t('admin.create.description')}
                />

                <section className="space-y-6">
                    <Heading
                        variant="small"
                        title={t('admin.create.business')}
                    />
                    {field('business_name', t('admin.create.business_name'))}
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
                            <SelectTrigger id="business_type" className="w-60">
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
                </section>

                <section className="space-y-6">
                    <Heading
                        variant="small"
                        title={t('admin.create.owner')}
                        description={t('admin.create.owner_hint')}
                    />
                    {field('owner_name', t('admin.create.owner_name'))}
                    {field('owner_phone', t('admin.create.owner_phone'), {
                        type: 'tel',
                        placeholder: '0772 123 456',
                    })}
                </section>

                <section className="space-y-6">
                    <Heading variant="small" title={t('admin.create.shop')} />
                    <div className="grid gap-6 sm:grid-cols-2">
                        {field('shop_name', t('admin.create.shop_name'))}
                        {field('shop_code', t('admin.create.shop_code'), {
                            placeholder: 'HRE1',
                            upper: true,
                        })}
                    </div>
                </section>

                <Button
                    type="submit"
                    disabled={processing}
                    data-test="create-client"
                >
                    {processing && <Spinner />}
                    {t('admin.create.submit')}
                </Button>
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
