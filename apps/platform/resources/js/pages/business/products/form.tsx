import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2, TriangleAlert, X } from 'lucide-react';
import type { FormEvent } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { formatMoment } from '@/lib/format';
import productRoutes, { index } from '@/routes/business/products';

type Prices = Record<string, Record<string, string>>;

type Variant = {
    id?: string;
    name: string;
    sku: string;
    barcodes: string[];
    cost: string;
    prices: Prices;
};

type SavedVariant = {
    id: string;
    name: string | null;
    sku: string;
    barcodes: string[];
    cost: string | null;
    prices: Prices;
    /** Prices worked out from the main currency where none is typed (ADR 0018). */
    derived: Prices;
    margin: {
        percent: string | null;
        profit: string;
        below_cost: boolean;
    } | null;
};

type Props = {
    product: {
        id: string;
        name: string;
        category_id: string | null;
        description: string | null;
        tax_category: string;
        available_for_sale: boolean;
        archived: boolean;
        variants: SavedVariant[];
    } | null;
    categories: { id: string; name: string; archived: boolean }[];
    priceLevels: { id: string; key: string | null; name: string }[];
    currencies: string[];
    baseCurrency: string;
    pricingMode: 'fixed' | 'derived';
    missingRates: string[];
    vatRegistered: boolean;
    taxCategories: { value: string; label: string }[];
    canSeeCosts: boolean;
    history: {
        kind: 'price' | 'cost';
        variant: string | null;
        level: string | null;
        currency: string;
        old: string | null;
        new: string | null;
        by: string | null;
        at: string;
    }[];
};

const NONE = 'none';

const emptyVariant = (): Variant => ({
    name: '',
    sku: '',
    barcodes: [],
    cost: '',
    prices: {},
});

/**
 * PRD-01, PRD-02, PRD-09, PRD-10, ADR 0017: add or change a product, its
 * variants, barcodes, cost and prices, and see its price history.
 */
export default function ProductForm({
    product,
    categories,
    priceLevels,
    currencies,
    baseCurrency,
    pricingMode,
    missingRates,
    vatRegistered,
    taxCategories,
    canSeeCosts,
    history,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        name: product?.name ?? '',
        category_id: product?.category_id ?? null,
        description: product?.description ?? '',
        tax_category: product?.tax_category ?? 'standard',
        available_for_sale: product?.available_for_sale ?? true,
        variants: product
            ? product.variants.map((variant): Variant => ({
                  id: variant.id,
                  name: variant.name ?? '',
                  sku: variant.sku,
                  barcodes: variant.barcodes,
                  cost: variant.cost ?? '',
                  prices: variant.prices,
              }))
            : [emptyVariant()],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const margins = new Map(
        product?.variants.map((variant) => [variant.id, variant.margin]) ?? [],
    );
    const derivedPrices = new Map(
        product?.variants.map((variant) => [variant.id, variant.derived]) ?? [],
    );

    const setVariant = (index: number, patch: Partial<Variant>): void =>
        form.setData(
            'variants',
            form.data.variants.map((variant, i) =>
                i === index ? { ...variant, ...patch } : variant,
            ),
        );

    const setPrice = (
        index: number,
        levelId: string,
        currency: string,
        value: string,
    ): void => {
        const prices = form.data.variants[index].prices;
        setVariant(index, {
            prices: {
                ...prices,
                [levelId]: { ...prices[levelId], [currency]: value },
            },
        });
    };

    const submit = (event: FormEvent): void => {
        event.preventDefault();

        if (product) {
            form.put(productRoutes.update.url(product.id));
        } else {
            form.post(productRoutes.store.url());
        }
    };

    const several = form.data.variants.length > 1;

    return (
        <>
            <Head
                title={
                    product
                        ? t('backoffice.products.edit_title', {
                              name: product.name,
                          })
                        : t('backoffice.products.new_title')
                }
            />

            <form onSubmit={submit} className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={
                            product
                                ? product.name
                                : t('backoffice.products.new_title')
                        }
                    />
                    {product && (
                        <div className="flex gap-2">
                            {product.archived ? (
                                <ConfirmAction
                                    url={productRoutes.restore.url(product.id)}
                                    trigger={
                                        <Button type="button" variant="outline">
                                            {t('backoffice.products.restore')}
                                        </Button>
                                    }
                                    title={t('backoffice.products.restore')}
                                    description={product.name}
                                    confirmLabel={t(
                                        'backoffice.products.restore',
                                    )}
                                    errorKey="product"
                                />
                            ) : (
                                <ConfirmAction
                                    url={productRoutes.archive.url(product.id)}
                                    trigger={
                                        <Button type="button" variant="ghost">
                                            {t('backoffice.products.archive')}
                                        </Button>
                                    }
                                    title={t(
                                        'backoffice.products.archive_title',
                                        {
                                            name: product.name,
                                        },
                                    )}
                                    description={t(
                                        'backoffice.products.archive_description',
                                    )}
                                    confirmLabel={t(
                                        'backoffice.products.archive',
                                    )}
                                    errorKey="product"
                                />
                            )}
                        </div>
                    )}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.details')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <div className="grid gap-6 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="name">
                                    {t('backoffice.products.name')}
                                </Label>
                                <Input
                                    id="name"
                                    required
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="category">
                                    {t('backoffice.products.category')}
                                </Label>
                                <Select
                                    value={form.data.category_id ?? NONE}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'category_id',
                                            value === NONE ? null : value,
                                        )
                                    }
                                >
                                    <SelectTrigger id="category">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={NONE}>
                                            {t(
                                                'backoffice.products.no_category',
                                            )}
                                        </SelectItem>
                                        {categories
                                            .filter(
                                                (category) =>
                                                    !category.archived ||
                                                    category.id ===
                                                        form.data.category_id,
                                            )
                                            .map((category) => (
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
                            </div>
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="description">
                                {t('backoffice.products.description_label')}
                            </Label>
                            <Input
                                id="description"
                                value={form.data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                            />
                            <InputError message={errors.description} />
                        </div>

                        <div className="flex flex-wrap items-start gap-8">
                            {/* TAX-01: only a VAT-registered business sees tax. */}
                            {vatRegistered && (
                                <div className="grid gap-2">
                                    <Label htmlFor="tax_category">
                                        {t('backoffice.products.tax_category')}
                                    </Label>
                                    <Select
                                        value={form.data.tax_category}
                                        onValueChange={(value) =>
                                            form.setData('tax_category', value)
                                        }
                                    >
                                        <SelectTrigger
                                            id="tax_category"
                                            className="w-48"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {taxCategories.map((category) => (
                                                <SelectItem
                                                    key={category.value}
                                                    value={category.value}
                                                >
                                                    {category.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={errors.tax_category} />
                                </div>
                            )}
                            <div className="flex items-start gap-3 pt-7">
                                <Checkbox
                                    id="available_for_sale"
                                    checked={form.data.available_for_sale}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'available_for_sale',
                                            checked === true,
                                        )
                                    }
                                />
                                <div className="grid gap-1">
                                    <Label htmlFor="available_for_sale">
                                        {t(
                                            'backoffice.products.available_for_sale',
                                        )}
                                    </Label>
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'backoffice.products.available_hint',
                                        )}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.variants_title')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.products.variants_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <InputError message={errors.variants} />
                        {form.data.variants.map((variant, i) => {
                            const margin = variant.id
                                ? margins.get(variant.id)
                                : null;

                            return (
                                <div
                                    key={variant.id ?? `new-${i}`}
                                    className="space-y-4 rounded-md border p-4"
                                    data-test="variant"
                                >
                                    <div className="grid gap-4 sm:grid-cols-[1fr_12rem_auto]">
                                        {several ? (
                                            <div className="grid gap-2">
                                                <Label
                                                    htmlFor={`variant-${i}-name`}
                                                >
                                                    {t(
                                                        'backoffice.products.variant_name',
                                                    )}
                                                </Label>
                                                <Input
                                                    id={`variant-${i}-name`}
                                                    placeholder={t(
                                                        'backoffice.products.variant_name_placeholder',
                                                    )}
                                                    value={variant.name}
                                                    onChange={(e) =>
                                                        setVariant(i, {
                                                            name: e.target
                                                                .value,
                                                        })
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        errors[
                                                            `variants.${i}.name`
                                                        ]
                                                    }
                                                />
                                            </div>
                                        ) : (
                                            <div />
                                        )}
                                        <div className="grid gap-2">
                                            <Label htmlFor={`variant-${i}-sku`}>
                                                {t('backoffice.products.sku')}
                                            </Label>
                                            <Input
                                                id={`variant-${i}-sku`}
                                                className="font-mono"
                                                maxLength={32}
                                                placeholder={t(
                                                    'backoffice.products.sku_placeholder',
                                                )}
                                                value={variant.sku}
                                                onChange={(e) =>
                                                    setVariant(i, {
                                                        sku: e.target.value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[`variants.${i}.sku`]
                                                }
                                            />
                                        </div>
                                        {several && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="self-end"
                                                aria-label={t(
                                                    'backoffice.products.remove_variant',
                                                )}
                                                onClick={() =>
                                                    form.setData(
                                                        'variants',
                                                        form.data.variants.filter(
                                                            (_, j) => j !== i,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        )}
                                    </div>

                                    <Barcodes
                                        index={i}
                                        barcodes={variant.barcodes}
                                        errors={errors}
                                        onChange={(barcodes) =>
                                            setVariant(i, { barcodes })
                                        }
                                    />

                                    {canSeeCosts && (
                                        <div className="grid gap-2 sm:w-64">
                                            <Label
                                                htmlFor={`variant-${i}-cost`}
                                            >
                                                {t(
                                                    'backoffice.products.cost_label',
                                                    {
                                                        currency: baseCurrency,
                                                    },
                                                )}
                                            </Label>
                                            <Input
                                                id={`variant-${i}-cost`}
                                                inputMode="decimal"
                                                value={variant.cost}
                                                onChange={(e) =>
                                                    setVariant(i, {
                                                        cost: e.target.value,
                                                    })
                                                }
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'backoffice.products.cost_hint',
                                                )}
                                            </p>
                                            <InputError
                                                message={
                                                    errors[`variants.${i}.cost`]
                                                }
                                            />
                                        </div>
                                    )}

                                    <div className="space-y-2">
                                        <div className="text-sm font-medium">
                                            {t('backoffice.products.prices')}
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'backoffice.products.prices_hint',
                                                {
                                                    currency: baseCurrency,
                                                },
                                            )}
                                        </p>
                                        {pricingMode === 'derived' &&
                                            currencies.length > 1 && (
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'backoffice.products.derived_hint',
                                                        {
                                                            currency:
                                                                baseCurrency,
                                                        },
                                                    )}
                                                </p>
                                            )}
                                        {missingRates.length > 0 && (
                                            <p className="text-xs text-amber-700 dark:text-amber-400">
                                                {t(
                                                    'backoffice.products.missing_rates',
                                                    {
                                                        currencies:
                                                            missingRates.join(
                                                                ', ',
                                                            ),
                                                    },
                                                )}
                                            </p>
                                        )}
                                        <div className="overflow-x-auto">
                                            <table className="text-sm">
                                                <thead>
                                                    <tr>
                                                        <th />
                                                        {currencies.map(
                                                            (currency) => (
                                                                <th
                                                                    key={
                                                                        currency
                                                                    }
                                                                    className="px-2 pb-1 text-left font-medium text-muted-foreground"
                                                                >
                                                                    {currency}
                                                                </th>
                                                            ),
                                                        )}
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {priceLevels.map(
                                                        (level) => (
                                                            <tr key={level.id}>
                                                                <td className="pr-3 text-muted-foreground">
                                                                    {level.name}
                                                                </td>
                                                                {currencies.map(
                                                                    (
                                                                        currency,
                                                                    ) => (
                                                                        <td
                                                                            key={
                                                                                currency
                                                                            }
                                                                            className="px-2 py-1"
                                                                        >
                                                                            <Input
                                                                                aria-label={`${level.name} ${currency}`}
                                                                                inputMode="decimal"
                                                                                className="w-28"
                                                                                placeholder={
                                                                                    (variant.id
                                                                                        ? derivedPrices.get(
                                                                                              variant.id,
                                                                                          )?.[
                                                                                              level
                                                                                                  .id
                                                                                          ]?.[
                                                                                              currency
                                                                                          ]
                                                                                        : undefined) ??
                                                                                    ''
                                                                                }
                                                                                value={
                                                                                    variant
                                                                                        .prices[
                                                                                        level
                                                                                            .id
                                                                                    ]?.[
                                                                                        currency
                                                                                    ] ??
                                                                                    ''
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setPrice(
                                                                                        i,
                                                                                        level.id,
                                                                                        currency,
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                            />
                                                                            <InputError
                                                                                message={
                                                                                    errors[
                                                                                        `variants.${i}.prices.${level.id}.${currency}`
                                                                                    ]
                                                                                }
                                                                            />
                                                                        </td>
                                                                    ),
                                                                )}
                                                            </tr>
                                                        ),
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                        <InputError
                                            message={
                                                errors[
                                                    `variants.${i}.prices`
                                                ] ??
                                                Object.entries(errors).find(
                                                    ([key]) =>
                                                        key.startsWith(
                                                            `variants.${i}.prices.`,
                                                        ) &&
                                                        key.split('.')
                                                            .length === 4,
                                                )?.[1]
                                            }
                                        />
                                    </div>

                                    {canSeeCosts && margin && (
                                        <MarginNote
                                            margin={margin}
                                            currency={baseCurrency}
                                        />
                                    )}
                                </div>
                            );
                        })}

                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                form.setData('variants', [
                                    ...form.data.variants,
                                    emptyVariant(),
                                ])
                            }
                            data-test="add-variant"
                        >
                            <Plus />
                            {t('backoffice.products.add_variant')}
                        </Button>
                    </CardContent>
                </Card>

                <div className="flex gap-3">
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-test="save-product"
                    >
                        {form.processing && <Spinner />}
                        {t('backoffice.products.save')}
                    </Button>
                    <Button type="button" variant="ghost" asChild>
                        <Link href={index()}>
                            {t('backoffice.common.cancel')}
                        </Link>
                    </Button>
                </div>
            </form>

            {product && (
                <Card className="mt-6">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.history')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {history.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('backoffice.products.history_none')}
                            </p>
                        ) : (
                            <ul
                                className="divide-y text-sm"
                                data-test="price-history"
                            >
                                {history.map((change, i) => (
                                    <li
                                        key={`${change.at}-${i}`}
                                        className="flex flex-wrap gap-x-3 gap-y-1 py-2"
                                    >
                                        <span className="font-medium">
                                            {change.kind === 'cost'
                                                ? t(
                                                      'backoffice.products.history_cost',
                                                      {
                                                          currency:
                                                              change.currency,
                                                      },
                                                  )
                                                : t(
                                                      'backoffice.products.history_price',
                                                      {
                                                          level:
                                                              change.level ??
                                                              '',
                                                          currency:
                                                              change.currency,
                                                      },
                                                  )}
                                            {change.variant &&
                                                ` · ${change.variant}`}
                                        </span>
                                        <span className="tabular-nums">
                                            {change.old === null
                                                ? t(
                                                      'backoffice.products.history_set',
                                                      {
                                                          new: change.new ?? '',
                                                      },
                                                  )
                                                : change.new === null
                                                  ? t(
                                                        'backoffice.products.history_removed',
                                                        {
                                                            old: change.old,
                                                        },
                                                    )
                                                  : t(
                                                        'backoffice.products.history_from_to',
                                                        {
                                                            old: change.old,
                                                            new: change.new,
                                                        },
                                                    )}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {formatMoment(change.at)}
                                            {change.by &&
                                                ` ${t(
                                                    'backoffice.products.history_by',
                                                    {
                                                        name: change.by,
                                                    },
                                                )}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            )}
        </>
    );
}

function Barcodes({
    index,
    barcodes,
    errors,
    onChange,
}: {
    index: number;
    barcodes: string[];
    errors: Record<string, string | undefined>;
    onChange: (barcodes: string[]) => void;
}) {
    const { t } = useTrans();
    const shown = barcodes.length === 0 ? [''] : barcodes;

    return (
        <div className="grid gap-2">
            <Label>{t('backoffice.products.barcodes')}</Label>
            {shown.map((barcode, j) => (
                <div key={j} className="flex items-center gap-2">
                    <Input
                        aria-label={`${t('backoffice.products.barcodes')} ${j + 1}`}
                        className="w-64 font-mono"
                        maxLength={64}
                        placeholder={t(
                            'backoffice.products.barcode_placeholder',
                        )}
                        value={barcode}
                        onChange={(e) =>
                            onChange(
                                shown.map((value, k) =>
                                    k === j ? e.target.value.trim() : value,
                                ),
                            )
                        }
                    />
                    {shown.length > 1 && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={t('backoffice.products.remove_barcode')}
                            onClick={() =>
                                onChange(shown.filter((_, k) => k !== j))
                            }
                        >
                            <X />
                        </Button>
                    )}
                    <InputError
                        message={errors[`variants.${index}.barcodes.${j}`]}
                    />
                </div>
            ))}
            <div>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => onChange([...shown, ''])}
                >
                    <Plus />
                    {t('backoffice.products.add_barcode')}
                </Button>
            </div>
        </div>
    );
}

function MarginNote({
    margin,
    currency,
}: {
    margin: { percent: string | null; profit: string; below_cost: boolean };
    currency: string;
}) {
    const { t } = useTrans();

    if (margin.below_cost) {
        return (
            <Alert variant="destructive" data-test="below-cost-warning">
                <TriangleAlert />
                <AlertDescription>
                    {t('backoffice.products.below_cost_warning', {
                        amount: margin.profit.replace('-', ''),
                        currency,
                    })}
                </AlertDescription>
            </Alert>
        );
    }

    return (
        <p className="text-sm text-muted-foreground" data-test="margin">
            {margin.percent !== null &&
                t('backoffice.products.margin_hint', {
                    percent: margin.percent,
                    profit: margin.profit,
                    currency,
                })}
        </p>
    );
}

ProductForm.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
