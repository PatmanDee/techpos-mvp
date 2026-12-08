import { Head, useForm } from '@inertiajs/react';
import {
    Building2,
    FileText,
    Hash,
    MapPin,
    Receipt,
    Store,
} from 'lucide-react';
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
import { create, store } from '@/routes/onboarding';

type Props = {
    businessTypes: { value: string; label: string }[];
    currencies: string[];
    baseCurrencies: string[];
    tinDigits: number;
    vatNumberDigits: number;
};

type OnboardingForm = {
    name: string;
    trading_name: string;
    address: string;
    business_type: string;
    vat_registered: boolean;
    tin: string;
    vat_number: string;
    base_currency: string;
    currencies: string[];
    store_name: string;
    store_code: string;
};

export default function OnboardingCreate({
    businessTypes,
    currencies,
    baseCurrencies,
    tinDigits,
    vatNumberDigits,
}: Props) {
    const form = useForm<OnboardingForm>({
        name: '',
        trading_name: '',
        address: '',
        business_type: 'general',
        vat_registered: false,
        tin: '',
        vat_number: '',
        base_currency: baseCurrencies[0] ?? 'USD',
        currencies,
        store_name: '',
        store_code: '',
    });

    const { data, setData, errors, processing } = form;

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(store.url());
    };

    const toggleCurrency = (code: string, enabled: boolean): void => {
        setData(
            'currencies',
            enabled
                ? currencies.filter(
                      (c) => c === code || data.currencies.includes(c),
                  )
                : data.currencies.filter((c) => c !== code),
        );
    };

    const chooseBaseCurrency = (code: string): void => {
        setData((current) => ({
            ...current,
            base_currency: code,
            currencies: currencies.filter(
                (c) => c === code || current.currencies.includes(c),
            ),
        }));
    };

    return (
        <>
            <Head title="Set up your business" />

            <form
                onSubmit={submit}
                className="mx-auto w-full max-w-2xl space-y-10 p-4"
            >
                <section className="space-y-6">
                    <Heading
                        title="Your business"
                        description="These details appear on receipts and invoices"
                    />

                    <div className="grid gap-2">
                        <Label htmlFor="name">Registered name</Label>
                        <Input
                            icon={Building2}
                            id="name"
                            required
                            autoFocus
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="Mbare Hardware (Pvt) Ltd"
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="trading_name">
                            Trading name (optional)
                        </Label>
                        <Input
                            icon={Store}
                            id="trading_name"
                            value={data.trading_name}
                            onChange={(e) =>
                                setData('trading_name', e.target.value)
                            }
                            placeholder="Mbare Hardware"
                        />
                        <InputError message={errors.trading_name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="address">Address (optional)</Label>
                        <Input
                            icon={MapPin}
                            id="address"
                            value={data.address}
                            onChange={(e) => setData('address', e.target.value)}
                            placeholder="12 Ardbennie Road, Mbare, Harare"
                        />
                        <InputError message={errors.address} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="business_type">Type of shop</Label>
                        <Select
                            value={data.business_type}
                            onValueChange={(value) =>
                                setData('business_type', value)
                            }
                        >
                            <SelectTrigger id="business_type">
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
                </section>

                <section className="space-y-6">
                    <Heading
                        title="Tax"
                        description="Only VAT-registered businesses charge VAT"
                    />

                    <div className="flex items-center space-x-3">
                        <Checkbox
                            id="vat_registered"
                            checked={data.vat_registered}
                            onCheckedChange={(checked) =>
                                setData('vat_registered', checked === true)
                            }
                        />
                        <Label htmlFor="vat_registered">
                            The business is registered for VAT with ZIMRA
                        </Label>
                    </div>
                    <InputError message={errors.vat_registered} />

                    {data.vat_registered && (
                        <div className="grid gap-6 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="tin">
                                    TIN ({tinDigits} digits)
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
                                    VAT number ({vatNumberDigits} digits)
                                </Label>
                                <Input
                                    icon={Receipt}
                                    id="vat_number"
                                    required
                                    inputMode="numeric"
                                    value={data.vat_number}
                                    onChange={(e) =>
                                        setData('vat_number', e.target.value)
                                    }
                                />
                                <InputError message={errors.vat_number} />
                            </div>
                        </div>
                    )}
                </section>

                <section className="space-y-6">
                    <Heading
                        title="Currencies"
                        description="Prices and reports use the main currency. Customers can pay in any currency you accept."
                    />

                    <div className="grid gap-2">
                        <Label htmlFor="base_currency">Main currency</Label>
                        <Select
                            value={data.base_currency}
                            onValueChange={chooseBaseCurrency}
                        >
                            <SelectTrigger id="base_currency">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {baseCurrencies.map((code) => (
                                    <SelectItem key={code} value={code}>
                                        {code}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.base_currency} />
                    </div>

                    <fieldset className="grid gap-3">
                        <legend className="mb-3 text-sm font-medium">
                            Currencies you accept
                        </legend>
                        {currencies.map((code) => (
                            <div
                                key={code}
                                className="flex items-center space-x-3"
                            >
                                <Checkbox
                                    id={`currency-${code}`}
                                    checked={data.currencies.includes(code)}
                                    disabled={code === data.base_currency}
                                    onCheckedChange={(checked) =>
                                        toggleCurrency(code, checked === true)
                                    }
                                />
                                <Label htmlFor={`currency-${code}`}>
                                    {code}
                                </Label>
                            </div>
                        ))}
                        <InputError message={errors.currencies} />
                    </fieldset>
                </section>

                <section className="space-y-6">
                    <Heading
                        title="Your first shop"
                        description="The short code starts every receipt number from this shop"
                    />

                    <div className="grid gap-6 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="store_name">Shop name</Label>
                            <Input
                                icon={Store}
                                id="store_name"
                                required
                                value={data.store_name}
                                onChange={(e) =>
                                    setData('store_name', e.target.value)
                                }
                                placeholder="Mbare shop"
                            />
                            <InputError message={errors.store_name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="store_code">Short code</Label>
                            <Input
                                icon={Hash}
                                id="store_code"
                                required
                                maxLength={8}
                                value={data.store_code}
                                onChange={(e) =>
                                    setData(
                                        'store_code',
                                        e.target.value.toUpperCase(),
                                    )
                                }
                                placeholder="MBR1"
                            />
                            <InputError message={errors.store_code} />
                        </div>
                    </div>
                </section>

                <Button
                    type="submit"
                    disabled={processing}
                    data-test="create-business-button"
                >
                    {processing && <Spinner />}
                    Create business
                </Button>
            </form>
        </>
    );
}

OnboardingCreate.layout = {
    breadcrumbs: [
        {
            title: 'Set up your business',
            href: create(),
        },
    ],
};
