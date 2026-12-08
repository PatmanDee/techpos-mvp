import { Head, Link, router, useForm } from '@inertiajs/react';
import { Calculator } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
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
import { index } from '@/routes/business/products';
import bulkRoutes from '@/routes/business/products/bulk';

type Counts = {
    products: number;
    categories_changed: number;
    prices_changed: number;
    unchanged: number;
    no_price: number;
    would_be_free: number;
    shop_prices_kept: number;
    below_cost: number;
};

type Preview = {
    counts: Counts;
    rows: {
        product: string;
        variant: string | null;
        pack: string | null;
        old: string | null;
        new: string;
        below_cost: boolean;
    }[];
};

type Props = {
    selection: {
        all: boolean;
        ids: string[];
        q: string;
        category_id: string | null;
        count: number;
        names: string[];
    };
    categories: { id: string; name: string }[];
    priceLevels: { id: string; key: string | null; name: string }[];
    currencies: string[];
    baseCurrency: string;
    shops: { id: string; name: string; code: string }[];
    steps: Record<string, string[]>;
    defaultSteps: Record<string, { step: string; rounding: string }>;
    canSeeCosts: boolean;
    maxVariants: number;
};

const NONE = 'none';

/**
 * PRD-14, LOC-01, ADR 0021: change the category and one price of many
 * products at once. A preview shows what would change and changes nothing;
 * the change is saved only after a preview of the same choices.
 */
export default function BulkEdit({
    selection,
    categories,
    priceLevels,
    currencies,
    baseCurrency,
    shops,
    steps,
    defaultSteps,
    canSeeCosts,
}: Props) {
    const { t } = useTrans();
    const retail = priceLevels.find((level) => level.key === 'retail');
    const form = useForm({
        product_ids: selection.ids,
        all: selection.all,
        q: selection.q,
        filter_category_id: selection.category_id,
        category_change: false,
        category_id: null as string | null,
        price_change: true,
        level_id: retail?.id ?? priceLevels[0]?.id ?? '',
        currency: baseCurrency,
        shop_id: null as string | null,
        mode: 'percent' as 'percent' | 'amount' | 'exact',
        direction: 'raise' as 'raise' | 'lower',
        value: '',
        step: defaultSteps[baseCurrency]?.step ?? '0.01',
        rounding: defaultSteps[baseCurrency]?.rounding ?? 'nearest',
        packs: false,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const [preview, setPreview] = useState<Preview | null>(null);
    const fingerprint = JSON.stringify(form.data);
    const [previewed, setPreviewed] = useState<string | null>(null);

    useEffect(
        () =>
            router.on('flash', (event) => {
                const flash = (event as CustomEvent).detail?.flash;
                const data = flash?.bulk_preview as Preview | undefined;

                if (data) {
                    setPreview(data);
                }
            }),
        [],
    );

    const adjusting = form.data.mode !== 'exact';
    const current = preview !== null && previewed === fingerprint;

    const showPreview = (event: FormEvent): void => {
        event.preventDefault();
        setPreview(null);
        setPreviewed(fingerprint);
        form.post(bulkRoutes.preview.url(), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const apply = (): void => {
        form.post(bulkRoutes.update.url());
    };

    const setCurrency = (currency: string): void =>
        form.setData({
            ...form.data,
            currency,
            step: defaultSteps[currency]?.step ?? form.data.step,
            rounding: defaultSteps[currency]?.rounding ?? form.data.rounding,
        });

    const counts = preview?.counts;
    const notes: string[] = counts
        ? (
              [
                  ['bulk_no_price', counts.no_price],
                  ['bulk_would_be_free', counts.would_be_free],
                  ['bulk_unchanged', counts.unchanged],
                  ['bulk_shop_prices_kept', counts.shop_prices_kept],
              ] as const
          )
              .filter(([, count]) => count > 0)
              .map(([key, count]) => t(`backoffice.products.${key}`, { count }))
        : [];

    return (
        <>
            <Head title={t('backoffice.products.bulk_title')} />

            <form onSubmit={showPreview} className="space-y-6">
                <Heading
                    title={t('backoffice.products.bulk_title')}
                    description={t('backoffice.products.bulk_description', {
                        count: selection.count,
                    })}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.bulk_products', {
                                count: selection.count,
                            })}
                        </CardTitle>
                        <CardDescription>
                            {selection.names.join(', ')}
                            {selection.count > selection.names.length &&
                                ` ${t('backoffice.products.bulk_and_more', {
                                    count:
                                        selection.count -
                                        selection.names.length,
                                })}`}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <InputError message={errors.product_ids} />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="category-change"
                                checked={form.data.category_change}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'category_change',
                                        checked === true,
                                    )
                                }
                            />
                            <Label htmlFor="category-change">
                                {t('backoffice.products.bulk_category')}
                            </Label>
                        </div>
                    </CardHeader>
                    {form.data.category_change && (
                        <CardContent className="space-y-1">
                            <Select
                                value={form.data.category_id ?? NONE}
                                onValueChange={(value) =>
                                    form.setData(
                                        'category_id',
                                        value === NONE ? null : value,
                                    )
                                }
                            >
                                <SelectTrigger
                                    className="w-64"
                                    aria-label={t(
                                        'backoffice.products.category',
                                    )}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={NONE}>
                                        {t('backoffice.products.no_category')}
                                    </SelectItem>
                                    {categories.map((category) => (
                                        <SelectItem
                                            key={category.id}
                                            value={category.id}
                                        >
                                            {category.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.category_id} />
                        </CardContent>
                    )}
                </Card>

                <Card>
                    <CardHeader>
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="price-change"
                                checked={form.data.price_change}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'price_change',
                                        checked === true,
                                    )
                                }
                            />
                            <Label htmlFor="price-change">
                                {t('backoffice.products.bulk_price')}
                            </Label>
                        </div>
                        <InputError message={errors.price_change} />
                    </CardHeader>
                    {form.data.price_change && (
                        <CardContent className="space-y-4">
                            <div className="flex flex-wrap gap-4">
                                <div className="grid gap-1">
                                    <Label>
                                        {t('backoffice.products.bulk_level')}
                                    </Label>
                                    <Select
                                        value={form.data.level_id}
                                        onValueChange={(value) =>
                                            form.setData('level_id', value)
                                        }
                                    >
                                        <SelectTrigger className="w-44">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {priceLevels.map((level) => (
                                                <SelectItem
                                                    key={level.id}
                                                    value={level.id}
                                                >
                                                    {level.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={errors.level_id} />
                                </div>
                                <div className="grid gap-1">
                                    <Label>
                                        {t('backoffice.products.bulk_currency')}
                                    </Label>
                                    <Select
                                        value={form.data.currency}
                                        onValueChange={setCurrency}
                                    >
                                        <SelectTrigger className="w-28">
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
                                    <InputError message={errors.currency} />
                                </div>
                                {shops.length > 0 && (
                                    <div className="grid gap-1">
                                        <Label>
                                            {t('backoffice.products.bulk_shop')}
                                        </Label>
                                        <Select
                                            value={form.data.shop_id ?? NONE}
                                            onValueChange={(value) =>
                                                form.setData(
                                                    'shop_id',
                                                    value === NONE
                                                        ? null
                                                        : value,
                                                )
                                            }
                                        >
                                            <SelectTrigger className="w-56">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value={NONE}>
                                                    {t(
                                                        'backoffice.products.bulk_all_shops',
                                                    )}
                                                </SelectItem>
                                                {shops.map((shop) => (
                                                    <SelectItem
                                                        key={shop.id}
                                                        value={shop.id}
                                                    >
                                                        {shop.name} ({shop.code}
                                                        )
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <InputError message={errors.shop_id} />
                                    </div>
                                )}
                            </div>

                            {shops.length > 0 && (
                                <p className="text-xs text-muted-foreground">
                                    {form.data.shop_id === null
                                        ? t(
                                              'backoffice.products.bulk_business_hint',
                                          )
                                        : t(
                                              'backoffice.products.bulk_shop_hint',
                                          )}
                                </p>
                            )}

                            <div className="flex flex-wrap items-end gap-4">
                                <div className="grid gap-1">
                                    <Label>
                                        {t('backoffice.products.bulk_how')}
                                    </Label>
                                    <Select
                                        value={
                                            form.data.mode === 'exact'
                                                ? 'exact'
                                                : `${form.data.direction}-${form.data.mode}`
                                        }
                                        onValueChange={(value) => {
                                            if (value === 'exact') {
                                                form.setData('mode', 'exact');

                                                return;
                                            }

                                            const [direction, mode] =
                                                value.split('-') as [
                                                    'raise' | 'lower',
                                                    'percent' | 'amount',
                                                ];
                                            form.setData({
                                                ...form.data,
                                                direction,
                                                mode,
                                            });
                                        }}
                                    >
                                        <SelectTrigger className="w-56">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {(
                                                [
                                                    'raise-percent',
                                                    'lower-percent',
                                                    'raise-amount',
                                                    'lower-amount',
                                                    'exact',
                                                ] as const
                                            ).map((option) => (
                                                <SelectItem
                                                    key={option}
                                                    value={option}
                                                >
                                                    {t(
                                                        `backoffice.products.bulk_mode.${option}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="grid gap-1">
                                    <Label htmlFor="bulk-value">
                                        {form.data.mode === 'percent'
                                            ? t(
                                                  'backoffice.products.bulk_percent',
                                              )
                                            : t(
                                                  'backoffice.products.bulk_amount',
                                                  {
                                                      currency:
                                                          form.data.currency,
                                                  },
                                              )}
                                    </Label>
                                    <Input
                                        icon={Calculator}
                                        id="bulk-value"
                                        inputMode="decimal"
                                        className="w-32"
                                        value={form.data.value}
                                        onChange={(e) =>
                                            form.setData(
                                                'value',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                {adjusting && (
                                    <>
                                        <div className="grid gap-1">
                                            <Label>
                                                {t(
                                                    'backoffice.products.bulk_round_to',
                                                )}
                                            </Label>
                                            <Select
                                                value={form.data.step}
                                                onValueChange={(value) =>
                                                    form.setData('step', value)
                                                }
                                            >
                                                <SelectTrigger className="w-28">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {[
                                                        ...new Set([
                                                            ...(steps[
                                                                form.data
                                                                    .currency
                                                            ] ?? []),
                                                            form.data.step,
                                                        ]),
                                                    ].map((step) => (
                                                        <SelectItem
                                                            key={step}
                                                            value={step}
                                                        >
                                                            {step}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="grid gap-1">
                                            <Label>
                                                {t(
                                                    'backoffice.products.bulk_rounding',
                                                )}
                                            </Label>
                                            <Select
                                                value={form.data.rounding}
                                                onValueChange={(value) =>
                                                    form.setData(
                                                        'rounding',
                                                        value,
                                                    )
                                                }
                                            >
                                                <SelectTrigger className="w-36">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {(
                                                        [
                                                            'nearest',
                                                            'up',
                                                            'down',
                                                        ] as const
                                                    ).map((rounding) => (
                                                        <SelectItem
                                                            key={rounding}
                                                            value={rounding}
                                                        >
                                                            {t(
                                                                `backoffice.products.bulk_rounding_${rounding}`,
                                                            )}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                    </>
                                )}
                            </div>
                            <InputError message={errors.value} />
                            <InputError message={errors.step} />

                            {adjusting ? (
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id="bulk-packs"
                                        checked={form.data.packs}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'packs',
                                                checked === true,
                                            )
                                        }
                                    />
                                    <Label htmlFor="bulk-packs">
                                        {t('backoffice.products.bulk_packs')}
                                    </Label>
                                </div>
                            ) : (
                                <p className="text-xs text-muted-foreground">
                                    {t('backoffice.products.bulk_exact_hint')}
                                </p>
                            )}
                            <p className="text-xs text-muted-foreground">
                                {t('backoffice.products.bulk_typed_hint')}
                            </p>
                        </CardContent>
                    )}
                </Card>

                <div className="flex flex-wrap gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing}
                        data-test="bulk-preview"
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.products.bulk_preview')}
                    </Button>
                    <Button
                        type="button"
                        disabled={form.processing || !current}
                        onClick={apply}
                        data-test="bulk-apply"
                    >
                        {t('backoffice.products.bulk_apply')}
                    </Button>
                    <Button type="button" variant="ghost" asChild>
                        <Link href={index()}>
                            {t('backoffice.common.cancel')}
                        </Link>
                    </Button>
                </div>
                {!current && (
                    <p className="text-xs text-muted-foreground">
                        {t('backoffice.products.bulk_preview_first')}
                    </p>
                )}
            </form>

            {current && counts && (
                <Card className="mt-6" data-test="bulk-result">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.bulk_preview_title')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.products.bulk_summary', {
                                prices: counts.prices_changed,
                                categories: counts.categories_changed,
                            })}
                            {canSeeCosts &&
                                counts.below_cost > 0 &&
                                ` ${t('backoffice.products.bulk_below_cost', {
                                    count: counts.below_cost,
                                })}`}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-3">
                        {notes.length > 0 && (
                            <ul className="list-disc pl-5 text-sm text-muted-foreground">
                                {notes.map((note) => (
                                    <li key={note}>{note}</li>
                                ))}
                            </ul>
                        )}
                        {preview.rows.length > 0 && (
                            <div className="overflow-x-auto rounded-md border">
                                <table className="w-full text-sm">
                                    <thead className="bg-muted/50 text-left text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2 font-medium">
                                                {t('backoffice.products.name')}
                                            </th>
                                            <th className="px-4 py-2 text-right font-medium">
                                                {t(
                                                    'backoffice.products.bulk_old',
                                                )}
                                            </th>
                                            <th className="px-4 py-2 text-right font-medium">
                                                {t(
                                                    'backoffice.products.bulk_new',
                                                )}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {preview.rows.map((row, i) => (
                                            <tr key={i}>
                                                <td className="px-4 py-2">
                                                    {row.product}
                                                    {row.variant &&
                                                        ` · ${row.variant}`}
                                                    {row.pack &&
                                                        ` · ${row.pack}`}
                                                </td>
                                                <td className="px-4 py-2 text-right tabular-nums">
                                                    {row.old ?? '—'}
                                                </td>
                                                <td className="px-4 py-2 text-right tabular-nums">
                                                    {row.new}
                                                    {row.below_cost && (
                                                        <Badge
                                                            variant="destructive"
                                                            className="ml-2"
                                                        >
                                                            {t(
                                                                'backoffice.products.below_cost',
                                                            )}
                                                        </Badge>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        {counts.prices_changed > preview.rows.length && (
                            <p className="text-xs text-muted-foreground">
                                {t('backoffice.products.bulk_first_rows', {
                                    count: preview.rows.length,
                                })}
                            </p>
                        )}
                    </CardContent>
                </Card>
            )}
        </>
    );
}

BulkEdit.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
