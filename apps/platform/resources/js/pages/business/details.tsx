import { Head, useForm } from '@inertiajs/react';
import { Card, CardContent } from '@/components/ui/card';
import { Building2, FileText, MapPin, Receipt, Store } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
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
import {
    barcodeSharing,
    edit,
    negativeStock,
    update,
} from '@/routes/business/details';

type Props = {
    business: {
        name: string;
        trading_name: string | null;
        address: string | null;
        business_type: string;
        vat_registered: boolean;
        tin: string | null;
        vat_number: string | null;
        base_currency: string;
        shares_barcodes: boolean;
        negative_stock: string;
    };
    negativeStockOptions: string[];
    businessTypes: { value: string; label: string }[];
    tinDigits: number;
    vatNumberDigits: number;
};

export default function BusinessDetails({
    business,
    negativeStockOptions,
    businessTypes,
    tinDigits,
    vatNumberDigits,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        name: business.name,
        trading_name: business.trading_name ?? '',
        address: business.address ?? '',
        business_type: business.business_type,
        vat_registered: business.vat_registered,
        tin: business.tin ?? '',
        vat_number: business.vat_number ?? '',
    });
    const { data, setData, errors, processing, isDirty } = form;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(update.url(), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <>
            <Head title={t('backoffice.details.title')} />

            <Card>
                <CardContent>
                    <form onSubmit={submit} className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('backoffice.details.title')}
                            description={t('backoffice.details.description')}
                        />

                        <div className="grid gap-2">
                            <Label htmlFor="name">
                                {t('backoffice.details.name')}
                            </Label>
                            <Input
                                icon={Building2}
                                id="name"
                                required
                                value={data.name}
                                onChange={(e) =>
                                    setData('name', e.target.value)
                                }
                            />
                            <InputError message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="trading_name">
                                {t('backoffice.details.trading_name')}
                            </Label>
                            <Input
                                icon={Store}
                                id="trading_name"
                                value={data.trading_name}
                                onChange={(e) =>
                                    setData('trading_name', e.target.value)
                                }
                            />
                            <InputError message={errors.trading_name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="address">
                                {t('backoffice.details.address')}
                            </Label>
                            <Input
                                icon={MapPin}
                                id="address"
                                value={data.address}
                                onChange={(e) =>
                                    setData('address', e.target.value)
                                }
                                placeholder={t(
                                    'backoffice.details.address_hint',
                                )}
                            />
                            <InputError message={errors.address} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="business_type">
                                {t('backoffice.details.business_type')}
                            </Label>
                            <Select
                                value={data.business_type}
                                onValueChange={(value) =>
                                    setData('business_type', value)
                                }
                            >
                                <SelectTrigger
                                    id="business_type"
                                    className="w-60"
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
                            <InputError message={errors.business_type} />
                        </div>

                        <div className="space-y-4">
                            <div className="flex items-center space-x-3">
                                <Checkbox
                                    id="vat_registered"
                                    checked={data.vat_registered}
                                    onCheckedChange={(checked) =>
                                        setData(
                                            'vat_registered',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label htmlFor="vat_registered">
                                    {t('backoffice.details.vat_registered')}
                                </Label>
                            </div>
                            <InputError message={errors.vat_registered} />

                            {data.vat_registered && (
                                <div className="grid gap-6 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="tin">
                                            {t('backoffice.details.tin', {
                                                digits: tinDigits,
                                            })}
                                        </Label>
                                        <Input
                                            icon={FileText}
                                            id="tin"
                                            required
                                            inputMode="numeric"
                                            value={data.tin}
                                            onChange={(e) =>
                                                setData('tin', e.target.value)
                                            }
                                        />
                                        <InputError message={errors.tin} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="vat_number">
                                            {t(
                                                'backoffice.details.vat_number',
                                                {
                                                    digits: vatNumberDigits,
                                                },
                                            )}
                                        </Label>
                                        <Input
                                            icon={Receipt}
                                            id="vat_number"
                                            required
                                            inputMode="numeric"
                                            value={data.vat_number}
                                            onChange={(e) =>
                                                setData(
                                                    'vat_number',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.vat_number}
                                        />
                                    </div>
                                </div>
                            )}
                        </div>

                        <p className="text-sm text-muted-foreground">
                            {t('backoffice.details.base_currency', {
                                currency: business.base_currency,
                            })}
                        </p>

                        <Button
                            type="submit"
                            disabled={processing || !isDirty}
                            data-test="save-business-details"
                        >
                            {processing && <Spinner />}
                            {t('backoffice.common.save')}
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <NegativeStock
                choice={business.negative_stock}
                options={negativeStockOptions}
            />
            <BarcodeSharing shares={business.shares_barcodes} />
        </>
    );
}

/**
 * POS-09, ADR 0027 part 8: what the till does when a sale would take an
 * item below zero. The till gets the choice with the business and enforces
 * it; the server never refuses a sale.
 */
function NegativeStock({
    choice,
    options,
}: {
    choice: string;
    options: string[];
}) {
    const { t } = useTrans();
    const form = useForm({ negative_stock: choice });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(negativeStock.url(), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <Card className="mt-6">
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    <Heading
                        variant="small"
                        title={t('backoffice.details.negative_stock_title')}
                        description={t(
                            'backoffice.details.negative_stock_description',
                        )}
                    />
                    <div className="grid max-w-md gap-2">
                        <Label htmlFor="negative_stock">
                            {t('backoffice.details.negative_stock')}
                        </Label>
                        <Select
                            value={form.data.negative_stock}
                            onValueChange={(value) =>
                                form.setData('negative_stock', value)
                            }
                        >
                            <SelectTrigger
                                id="negative_stock"
                                className="w-full"
                                aria-invalid={
                                    form.errors.negative_stock !== undefined
                                }
                                data-test="negative-stock"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {options.map((option) => (
                                    <SelectItem key={option} value={option}>
                                        {t(
                                            `backoffice.details.negative_stock_choices.${option}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                `backoffice.details.negative_stock_hints.${form.data.negative_stock}`,
                            )}
                        </p>
                        <InputError message={form.errors.negative_stock} />
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing || !form.isDirty}
                        data-test="save-negative-stock"
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.details.negative_stock_save')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

/**
 * MIG-01, ADR 0023: whether this business suggests its manufacturers'
 * barcodes and product names to the shared catalogue. The owner's choice.
 */
function BarcodeSharing({ shares }: { shares: boolean }) {
    const { t } = useTrans();
    const form = useForm({ shares_barcodes: shares });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(barcodeSharing.url(), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <Card className="mt-6">
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    <Heading
                        variant="small"
                        title={t('backoffice.details.sharing_title')}
                        description={t(
                            'backoffice.details.sharing_description',
                        )}
                    />
                    <div className="flex items-center space-x-3">
                        <Checkbox
                            id="shares_barcodes"
                            checked={form.data.shares_barcodes}
                            onCheckedChange={(checked) =>
                                form.setData(
                                    'shares_barcodes',
                                    checked === true,
                                )
                            }
                        />
                        <Label htmlFor="shares_barcodes">
                            {t('backoffice.details.sharing')}
                        </Label>
                    </div>
                    {shares && !form.data.shares_barcodes && (
                        <p className="text-sm text-muted-foreground">
                            {t('backoffice.details.sharing_off_hint')}
                        </p>
                    )}
                    <InputError message={form.errors.shares_barcodes} />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing || !form.isDirty}
                        data-test="save-barcode-sharing"
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.details.sharing_save')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

BusinessDetails.layout = {
    breadcrumbs: [{ title: 'backoffice.details.title', href: edit() }],
};
