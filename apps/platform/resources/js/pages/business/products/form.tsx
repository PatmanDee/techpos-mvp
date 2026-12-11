import { Head, Link, useForm } from '@inertiajs/react';
import {
    AlignLeft,
    Archive,
    ArchiveRestore,
    Banknote,
    Hash,
    Layers,
    Package,
    Plus,
    Tag,
    Trash2,
    Warehouse,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { RowMenu } from '@/components/data-table';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import {
    BarcodeLookupNote,
    lookUpBarcode,
    type BarcodeLookup,
} from '@/components/products/barcode-lookup';
import { Barcodes } from '@/components/products/barcodes';
import { MarginNote, type Margin } from '@/components/products/margin-note';
import { PriceGrid, type Prices } from '@/components/products/price-grid';
import {
    ProductImages,
    type ProductImage,
} from '@/components/products/product-images';
import {
    ShopPricesFields,
    type Shop,
    type ShopPrices,
} from '@/components/products/shop-prices';
import {
    Packs,
    type Pack,
    type SavedPackInfo,
} from '@/components/products/packs';
import { TilePicker, type Tile } from '@/components/products/tile-picker';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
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
import categoryRoutes from '@/routes/business/categories';
import productRoutes, { index } from '@/routes/business/products';
import stockRoutes from '@/routes/business/stock';

type Variant = {
    id?: string;
    name: string;
    sku: string;
    barcodes: string[];
    cost: string;
    prices: Prices;
    shop_prices: ShopPrices;
    unit: string;
    open_price: boolean;
    /** INV-05, ADR 0027: whether the item keeps stock, and when it is low. */
    track_stock: boolean;
    low_stock_at: string;
    packs: Pack[];
};

type SavedVariant = {
    id: string;
    name: string | null;
    sku: string;
    barcodes: string[];
    cost: string | null;
    prices: Prices;
    shop_prices: ShopPrices;
    /** Prices worked out from the main currency where none is typed (ADR 0018). */
    derived: Prices;
    margin: Margin | null;
    unit: string;
    open_price: boolean;
    track_stock: boolean;
    low_stock_at: string | null;
    /** Stock has moved, so the unit cannot change (ADR 0027). */
    has_stock_movements: boolean;
    packs: (Omit<Pack, 'id'> & { id: string } & SavedPackInfo)[];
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
        tile: Tile;
        images: ProductImage[];
        variants: SavedVariant[];
    } | null;
    units: { value: string; label: string; fractions: boolean }[];
    tileColours: string[];
    categories: { id: string; name: string; archived: boolean }[];
    /** LOC-01: the active shops, only when there are two or more. */
    shops: Shop[];
    priceLevels: { id: string; key: string | null; name: string }[];
    currencies: string[];
    baseCurrency: string;
    pricingMode: 'fixed' | 'derived';
    missingRates: string[];
    vatRegistered: boolean;
    taxCategories: { value: string; label: string }[];
    canSeeCosts: boolean;
    /** May see stock levels (ADR 0027). */
    keepsStock: boolean;
    history: {
        kind: 'price' | 'cost';
        variant: string | null;
        pack: string | null;
        level: string | null;
        shop: string | null;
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
    shop_prices: {},
    unit: 'each',
    open_price: false,
    track_stock: true,
    low_stock_at: '',
    packs: [],
});

/**
 * PRD-01 to PRD-04, PRD-06, PRD-09, PRD-10, PRD-15, ADR 0017, ADR 0020: add
 * or change a product, its till button, images, variants, units, barcodes,
 * cost, prices and packs, and see its price history. Laid out in two
 * columns (ADR 0024): details, images and variants with their prices on the
 * left; organisation and the till button on the right; Cancel and Save in
 * the page header.
 */
export default function ProductForm({
    product,
    units,
    tileColours,
    categories,
    shops,
    priceLevels,
    currencies,
    baseCurrency,
    pricingMode,
    missingRates,
    vatRegistered,
    taxCategories,
    canSeeCosts,
    keepsStock,
    history,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        name: product?.name ?? '',
        category_id: product?.category_id ?? null,
        description: product?.description ?? '',
        tax_category: product?.tax_category ?? 'standard',
        available_for_sale: product?.available_for_sale ?? true,
        tile:
            product?.tile ??
            ({ colour: null, shape: 'square', image: false } as Tile),
        variants: product
            ? product.variants.map((variant): Variant => ({
                  id: variant.id,
                  name: variant.name ?? '',
                  sku: variant.sku,
                  barcodes: variant.barcodes,
                  cost: variant.cost ?? '',
                  prices: variant.prices,
                  shop_prices: variant.shop_prices,
                  unit: variant.unit,
                  open_price: variant.open_price,
                  track_stock: variant.track_stock,
                  low_stock_at: variant.low_stock_at ?? '',
                  packs: variant.packs.map((pack) => ({
                      id: pack.id,
                      name: pack.name,
                      factor: pack.factor,
                      sold: pack.sold,
                      bought: pack.bought,
                      barcodes: pack.barcodes,
                      prices: pack.prices,
                      shop_prices: pack.shop_prices,
                  })),
              }))
            : [emptyVariant()],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const margins = new Map(
        product?.variants.map((variant) => [variant.id, variant.margin]) ?? [],
    );
    const unitLocked = new Set(
        product?.variants
            .filter((variant) => variant.has_stock_movements)
            .map((variant) => variant.id) ?? [],
    );
    const derivedPrices = new Map(
        product?.variants.map((variant) => [variant.id, variant.derived]) ?? [],
    );
    const savedPacks = new Map<string, SavedPackInfo>(
        product?.variants.flatMap((variant) =>
            variant.packs.map((pack): [string, SavedPackInfo] => [
                pack.id,
                { worked_out: pack.worked_out, margin: pack.margin },
            ]),
        ) ?? [],
    );
    const unitLabel = (value: string): string =>
        units.find((unit) => unit.value === value)?.label ?? value;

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

    // MIG-01, ADR 0023: a new product's barcode, typed or scanned, asks the
    // shared catalogue. A name found fills an empty name and category only.
    const [lookup, setLookup] = useState<{
        index: number;
        result: BarcodeLookup;
    } | null>(null);

    const lookUp = (index: number, barcode: string): void => {
        // lookUpBarcode never rejects: a failure resolves to null.
        void lookUpBarcode(barcode).then((result) => {
            if (result === null) {
                return;
            }

            setLookup(result.status === 'unknown' ? null : { index, result });

            if (result.status === 'found') {
                form.setData((data) => ({
                    ...data,
                    name: data.name.trim() === '' ? result.name : data.name,
                    category_id: data.category_id ?? result.category_id,
                }));
            }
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
                    <div className="flex items-center gap-2">
                        {product && <ArchiveMenu product={product} />}
                        <Button type="button" variant="secondary" asChild>
                            <Link href={index()}>
                                {t('backoffice.common.cancel')}
                            </Link>
                        </Button>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            data-test="save-product"
                        >
                            {form.processing && <Spinner />}
                            {t('backoffice.products.save')}
                        </Button>
                    </div>
                </div>

                <div className="grid items-start gap-6 lg:grid-cols-3">
                    <div className="min-w-0 space-y-6 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('backoffice.products.details')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-6">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">
                                        {t('backoffice.products.name')}
                                    </Label>
                                    <Input
                                        icon={Package}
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
                                    <Label htmlFor="description">
                                        {t(
                                            'backoffice.products.description_label',
                                        )}
                                    </Label>
                                    <Input
                                        icon={AlignLeft}
                                        id="description"
                                        value={form.data.description}
                                        onChange={(e) =>
                                            form.setData(
                                                'description',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={errors.description} />
                                </div>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('backoffice.products.images')}
                                </CardTitle>
                                <CardDescription>
                                    {t('backoffice.products.images_hint')}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                {product ? (
                                    <ProductImages
                                        productId={product.id}
                                        productName={product.name}
                                        images={product.images}
                                    />
                                ) : (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'backoffice.products.images_after_save',
                                        )}
                                    </p>
                                )}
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
                                                            icon={Layers}
                                                            id={`variant-${i}-name`}
                                                            placeholder={t(
                                                                'backoffice.products.variant_name_placeholder',
                                                            )}
                                                            value={variant.name}
                                                            onChange={(e) =>
                                                                setVariant(i, {
                                                                    name: e
                                                                        .target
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
                                                    <Label
                                                        htmlFor={`variant-${i}-sku`}
                                                    >
                                                        {t(
                                                            'backoffice.products.sku',
                                                        )}
                                                    </Label>
                                                    <Input
                                                        icon={Hash}
                                                        id={`variant-${i}-sku`}
                                                        className="font-mono"
                                                        maxLength={32}
                                                        placeholder={t(
                                                            'backoffice.products.sku_placeholder',
                                                        )}
                                                        value={variant.sku}
                                                        onChange={(e) =>
                                                            setVariant(i, {
                                                                sku: e.target
                                                                    .value,
                                                            })
                                                        }
                                                    />
                                                    {i === 0 && (
                                                        <Hint>
                                                            {t(
                                                                'backoffice.products.sku_hint',
                                                            )}
                                                        </Hint>
                                                    )}
                                                    <InputError
                                                        message={
                                                            errors[
                                                                `variants.${i}.sku`
                                                            ]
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
                                                                    (_, j) =>
                                                                        j !== i,
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 />
                                                    </Button>
                                                )}
                                            </div>

                                            <div className="flex flex-wrap items-start gap-6">
                                                <div className="grid gap-2">
                                                    <Label
                                                        htmlFor={`variant-${i}-unit`}
                                                    >
                                                        {t(
                                                            'backoffice.products.unit',
                                                        )}
                                                    </Label>
                                                    <Select
                                                        value={variant.unit}
                                                        disabled={
                                                            variant.id !==
                                                                undefined &&
                                                            unitLocked.has(
                                                                variant.id,
                                                            )
                                                        }
                                                        onValueChange={(
                                                            value,
                                                        ) =>
                                                            setVariant(i, {
                                                                unit: value,
                                                            })
                                                        }
                                                    >
                                                        <SelectTrigger
                                                            id={`variant-${i}-unit`}
                                                            className="w-32"
                                                        >
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {units.map(
                                                                (unit) => (
                                                                    <SelectItem
                                                                        key={
                                                                            unit.value
                                                                        }
                                                                        value={
                                                                            unit.value
                                                                        }
                                                                    >
                                                                        {
                                                                            unit.label
                                                                        }
                                                                    </SelectItem>
                                                                ),
                                                            )}
                                                        </SelectContent>
                                                    </Select>
                                                    <p className="text-xs text-muted-foreground">
                                                        {variant.id !==
                                                            undefined &&
                                                        unitLocked.has(
                                                            variant.id,
                                                        )
                                                            ? t(
                                                                  'backoffice.products.unit_locked',
                                                              )
                                                            : t(
                                                                  'backoffice.products.unit_hint',
                                                                  {
                                                                      unit: unitLabel(
                                                                          variant.unit,
                                                                      ),
                                                                  },
                                                              )}
                                                    </p>
                                                    <InputError
                                                        message={
                                                            errors[
                                                                `variants.${i}.unit`
                                                            ]
                                                        }
                                                    />
                                                </div>
                                                <div className="flex items-start gap-3 pt-7">
                                                    <Checkbox
                                                        id={`variant-${i}-open-price`}
                                                        checked={
                                                            variant.open_price
                                                        }
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            setVariant(i, {
                                                                open_price:
                                                                    checked ===
                                                                    true,
                                                            })
                                                        }
                                                    />
                                                    <div className="grid gap-1">
                                                        <Label
                                                            htmlFor={`variant-${i}-open-price`}
                                                        >
                                                            {t(
                                                                'backoffice.products.open_price',
                                                            )}
                                                        </Label>
                                                        <p className="text-xs text-muted-foreground">
                                                            {t(
                                                                'backoffice.products.open_price_hint',
                                                            )}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="flex flex-wrap items-start gap-6">
                                                <div className="flex items-start gap-3">
                                                    <Checkbox
                                                        id={`variant-${i}-track-stock`}
                                                        checked={
                                                            variant.track_stock
                                                        }
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            setVariant(i, {
                                                                track_stock:
                                                                    checked ===
                                                                    true,
                                                            })
                                                        }
                                                        data-test={`variant-${i}-track-stock`}
                                                    />
                                                    <div className="grid gap-1">
                                                        <Label
                                                            htmlFor={`variant-${i}-track-stock`}
                                                        >
                                                            {t(
                                                                'backoffice.products.track_stock',
                                                            )}
                                                        </Label>
                                                        <p className="max-w-64 text-xs text-muted-foreground">
                                                            {t(
                                                                'backoffice.products.track_stock_hint',
                                                            )}
                                                        </p>
                                                        {keepsStock &&
                                                            variant.id && (
                                                                <Link
                                                                    href={stockRoutes.show(
                                                                        variant.id,
                                                                    )}
                                                                    className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                                                >
                                                                    <Warehouse className="size-3.5" />
                                                                    {t(
                                                                        'backoffice.products.view_stock',
                                                                    )}
                                                                </Link>
                                                            )}
                                                    </div>
                                                </div>
                                                {variant.track_stock && (
                                                    <div className="grid gap-2 sm:w-48">
                                                        <Label
                                                            htmlFor={`variant-${i}-low-stock-at`}
                                                        >
                                                            {t(
                                                                'backoffice.products.low_stock_at',
                                                            )}
                                                        </Label>
                                                        <Input
                                                            id={`variant-${i}-low-stock-at`}
                                                            inputMode={
                                                                variant.unit ===
                                                                'each'
                                                                    ? 'numeric'
                                                                    : 'decimal'
                                                            }
                                                            value={
                                                                variant.low_stock_at
                                                            }
                                                            onChange={(e) =>
                                                                setVariant(i, {
                                                                    low_stock_at:
                                                                        e.target
                                                                            .value,
                                                                })
                                                            }
                                                        />
                                                        <p className="text-xs text-muted-foreground">
                                                            {t(
                                                                'backoffice.products.low_stock_at_hint',
                                                                {
                                                                    unit: unitLabel(
                                                                        variant.unit,
                                                                    ),
                                                                },
                                                            )}
                                                        </p>
                                                        <InputError
                                                            message={
                                                                errors[
                                                                    `variants.${i}.low_stock_at`
                                                                ]
                                                            }
                                                        />
                                                    </div>
                                                )}
                                            </div>

                                            <Barcodes
                                                errorPrefix={`variants.${i}.barcodes`}
                                                barcodes={variant.barcodes}
                                                errors={errors}
                                                onChange={(barcodes) =>
                                                    setVariant(i, { barcodes })
                                                }
                                                onLookup={
                                                    product
                                                        ? undefined
                                                        : (barcode) =>
                                                              lookUp(i, barcode)
                                                }
                                            />
                                            {lookup?.index === i && (
                                                <BarcodeLookupNote
                                                    result={lookup.result}
                                                />
                                            )}

                                            {canSeeCosts && (
                                                <div className="grid gap-2 sm:w-64">
                                                    <Label
                                                        htmlFor={`variant-${i}-cost`}
                                                    >
                                                        {t(
                                                            'backoffice.products.cost_label',
                                                            {
                                                                currency:
                                                                    baseCurrency,
                                                            },
                                                        )}
                                                    </Label>
                                                    <Input
                                                        icon={Banknote}
                                                        id={`variant-${i}-cost`}
                                                        inputMode="decimal"
                                                        value={variant.cost}
                                                        onChange={(e) =>
                                                            setVariant(i, {
                                                                cost: e.target
                                                                    .value,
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
                                                            errors[
                                                                `variants.${i}.cost`
                                                            ]
                                                        }
                                                    />
                                                </div>
                                            )}

                                            <div className="space-y-2">
                                                <div className="text-sm font-medium">
                                                    {t(
                                                        'backoffice.products.prices',
                                                    )}{' '}
                                                    <span className="font-normal text-muted-foreground">
                                                        {t(
                                                            'backoffice.products.per_unit',
                                                            {
                                                                unit: unitLabel(
                                                                    variant.unit,
                                                                ),
                                                            },
                                                        )}
                                                    </span>
                                                </div>
                                                {!variant.open_price && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            'backoffice.products.prices_hint',
                                                            {
                                                                currency:
                                                                    baseCurrency,
                                                            },
                                                        )}
                                                    </p>
                                                )}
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
                                                <PriceGrid
                                                    idPrefix={`variant-${i}-price`}
                                                    priceLevels={priceLevels}
                                                    currencies={currencies}
                                                    prices={variant.prices}
                                                    workedOut={
                                                        variant.id
                                                            ? derivedPrices.get(
                                                                  variant.id,
                                                              )
                                                            : undefined
                                                    }
                                                    errors={errors}
                                                    errorPrefix={`variants.${i}.prices`}
                                                    onChange={(
                                                        levelId,
                                                        currency,
                                                        value,
                                                    ) =>
                                                        setPrice(
                                                            i,
                                                            levelId,
                                                            currency,
                                                            value,
                                                        )
                                                    }
                                                />
                                            </div>

                                            <ShopPricesFields
                                                idPrefix={`variant-${i}-shop-price`}
                                                shops={shops}
                                                priceLevels={priceLevels}
                                                currencies={currencies}
                                                businessPrices={variant.prices}
                                                value={variant.shop_prices}
                                                errors={errors}
                                                errorPrefix={`variants.${i}.shop_prices`}
                                                onChange={(shopPrices) =>
                                                    setVariant(i, {
                                                        shop_prices: shopPrices,
                                                    })
                                                }
                                            />

                                            {canSeeCosts && margin && (
                                                <MarginNote
                                                    margin={margin}
                                                    currency={baseCurrency}
                                                />
                                            )}

                                            {!variant.open_price && (
                                                <Packs
                                                    variantIndex={i}
                                                    unit={unitLabel(
                                                        variant.unit,
                                                    )}
                                                    packs={variant.packs}
                                                    saved={savedPacks}
                                                    shops={shops}
                                                    priceLevels={priceLevels}
                                                    currencies={currencies}
                                                    baseCurrency={baseCurrency}
                                                    canSeeCosts={canSeeCosts}
                                                    errors={errors}
                                                    onChange={(packs) =>
                                                        setVariant(i, { packs })
                                                    }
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

                        {product && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        {t('backoffice.products.history')}
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    {history.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'backoffice.products.history_none',
                                            )}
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
                                                        {change.pack &&
                                                            ` · ${change.pack}`}
                                                        {change.shop &&
                                                            ` · ${change.shop}`}
                                                    </span>
                                                    <span className="tabular-nums">
                                                        {change.old === null
                                                            ? t(
                                                                  'backoffice.products.history_set',
                                                                  {
                                                                      new:
                                                                          change.new ??
                                                                          '',
                                                                  },
                                                              )
                                                            : change.new ===
                                                                null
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
                                                        {formatMoment(
                                                            change.at,
                                                        )}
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
                    </div>

                    <div className="min-w-0 space-y-6">
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('backoffice.products.organisation')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-6">
                                <div className="grid gap-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <Label htmlFor="category">
                                            {t('backoffice.products.category')}
                                        </Label>
                                        <AddCategory
                                            forProduct={product?.id ?? 'new'}
                                            onAdded={(id) =>
                                                form.setData('category_id', id)
                                            }
                                        />
                                    </div>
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
                                            id="category"
                                            className="w-full"
                                        >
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
                                                            form.data
                                                                .category_id,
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

                                {/* TAX-01: only a VAT-registered business sees tax. */}
                                {vatRegistered && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="tax_category">
                                            {t(
                                                'backoffice.products.tax_category',
                                            )}
                                        </Label>
                                        <Select
                                            value={form.data.tax_category}
                                            onValueChange={(value) =>
                                                form.setData(
                                                    'tax_category',
                                                    value,
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                id="tax_category"
                                                className="w-full"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {taxCategories.map(
                                                    (category) => (
                                                        <SelectItem
                                                            key={category.value}
                                                            value={
                                                                category.value
                                                            }
                                                        >
                                                            {category.label}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                        <Hint>
                                            {t(
                                                'backoffice.products.tax_category_hint',
                                            )}
                                        </Hint>
                                        <InputError
                                            message={errors.tax_category}
                                        />
                                    </div>
                                )}
                                <div className="flex items-start gap-3">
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
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('backoffice.products.tile')}
                                </CardTitle>
                                <CardDescription>
                                    {t('backoffice.products.tile_hint')}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <TilePicker
                                    tile={form.data.tile}
                                    colours={tileColours}
                                    name={form.data.name}
                                    imageUrl={
                                        product?.images[0]?.thumb_url ?? null
                                    }
                                    errors={errors}
                                    onChange={(tile) =>
                                        form.setData('tile', tile)
                                    }
                                />
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </form>
        </>
    );
}

/** The header's "⋮" menu: archive the product, or restore it. */
function ArchiveMenu({
    product,
}: {
    product: { id: string; name: string; archived: boolean };
}) {
    const { t } = useTrans();
    const [asking, setAsking] = useState(false);

    return (
        <>
            <RowMenu
                label={t('backoffice.table.more_actions', {
                    name: product.name,
                })}
                test="product-menu"
            >
                <DropdownMenuItem onSelect={() => setAsking(true)}>
                    {product.archived ? <ArchiveRestore /> : <Archive />}
                    {product.archived
                        ? t('backoffice.products.restore')
                        : t('backoffice.products.archive')}
                </DropdownMenuItem>
            </RowMenu>
            {product.archived ? (
                <ConfirmAction
                    url={productRoutes.restore.url(product.id)}
                    open={asking}
                    onOpenChange={setAsking}
                    tone="default"
                    title={t('backoffice.products.restore_title', {
                        name: product.name,
                    })}
                    description={t('backoffice.products.restore_description')}
                    confirmLabel={t('backoffice.products.restore')}
                    errorKey="product"
                />
            ) : (
                <ConfirmAction
                    url={productRoutes.archive.url(product.id)}
                    open={asking}
                    onOpenChange={setAsking}
                    title={t('backoffice.products.archive_title', {
                        name: product.name,
                    })}
                    description={t('backoffice.products.archive_description')}
                    confirmLabel={t('backoffice.products.archive')}
                    errorKey="product"
                />
            )}
        </>
    );
}

/**
 * "Add a category" next to the category field: names a new category in a
 * dialog, then chooses it. The server goes back to this form (ADR 0024),
 * whose own fields keep what was typed.
 */
function AddCategory({
    forProduct,
    onAdded,
}: {
    forProduct: string;
    onAdded: (id: string) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '', for_product: forProduct });

    const submit = (event: FormEvent): void => {
        // The dialog is portalled, but React events still reach the product form.
        event.preventDefault();
        event.stopPropagation();
        form.post(categoryRoutes.store.url(), {
            errorBag: 'category',
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const name = form.data.name.trim().toLowerCase();
                const added = (
                    page.props.categories as Props['categories']
                ).find((category) => category.name.toLowerCase() === name);

                if (added) {
                    onAdded(added.id);
                }

                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.clearErrors();
            }}
        >
            <Button
                type="button"
                variant="link"
                size="sm"
                className="h-auto p-0"
                onClick={() => setOpen(true)}
                data-test="add-category"
            >
                <Plus />
                {t('backoffice.categories.add')}
            </Button>
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.categories.add')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="new-category">
                            {t('backoffice.categories.name')}
                        </Label>
                        <Input
                            icon={Tag}
                            id="new-category"
                            required
                            maxLength={64}
                            autoFocus
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                {t('backoffice.common.cancel')}
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('backoffice.categories.add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

ProductForm.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
