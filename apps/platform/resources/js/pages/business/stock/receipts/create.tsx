import { Head, Link, router, useForm } from '@inertiajs/react';
import { Calculator, Info, Plus, Search, X } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import {
    DataTable,
    TableBody,
    TableHead,
    TableRow,
    Td,
    Th,
} from '@/components/data-table';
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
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
import { cn } from '@/lib/utils';
import { uuidv7 } from '@/lib/uuid';
import { index as stockIndex } from '@/routes/business/stock';
import receipts from '@/routes/business/stock/receipts';
import suppliersRoutes from '@/routes/business/suppliers';

type Pack = { id: string; name: string; factor: string };

type Found = {
    variant_id: string;
    name: string;
    sku: string;
    unit: string;
    fractions: boolean;
    /** In the chosen shop when found. */
    level: string;
    /** The packs the item is bought in. */
    packs: Pack[];
    /** The pack to start with: a scanned pack, or the one last bought. */
    pack_id: string | null;
    supplier_code: string | null;
};

type Line = {
    variant_id: string;
    pack_id: string | null;
    quantity: string;
    unit_cost: string;
    supplier_code: string;
};

type Supplier = { id: string; name: string; currency: string | null };

/** SUP-09: an order to receive against, its lines as items found. */
type OrderStart = {
    id: string;
    number: string;
    store_id: string;
    date: string;
    lines: {
        item: Found;
        pack_id: string | null;
        quantity: string;
        supplier_code: string | null;
    }[];
};

type Preview = {
    lines: {
        variant_id: string;
        name: string;
        sku: string;
        unit: string;
        pack: string | null;
        quantity: string;
        units: string;
        now: string;
        after: string;
        total: string;
        cost_now: string | null;
        cost_after: string | null;
    }[];
    total: string;
    total_in_base: string | null;
    currency: string;
    base_currency: string;
};

type Props = {
    shops: { id: string; name: string; code: string }[];
    suppliers: Supplier[];
    currencies: string[];
    baseCurrency: string;
    /** Each shop's rates in force: units of a currency per 1 base unit. */
    rates: Record<string, Record<string, string>>;
    start: { supplier_id: string | null; order: OrderStart | null };
    maxLines: number;
    canSeeCosts: boolean;
};

/** Items are looked up from this many characters. */
const MIN_QUERY = 2;

/** The Select value for buying single units, not a pack. */
const SINGLE = 'single';

/** The Select value for no supplier. */
const NONE = 'none';

/**
 * SUP-03, SUP-04, INV-07, ADR 0028: receive a delivery into one shop. Choose the
 * shop and (optionally) the supplier, the currency the invoice is in and
 * its rate, then add each item with how it was bought and what one cost.
 * A review shows each level and item cost now and after, and saves
 * nothing; the delivery is saved only after a review of the same lines.
 * The form makes its own id, so saving twice saves once.
 */
export default function ReceiveStock({
    shops,
    suppliers: initialSuppliers,
    currencies,
    baseCurrency,
    rates,
    start,
    maxLines,
    canSeeCosts,
}: Props) {
    const { t } = useTrans();
    const [suppliers, setSuppliers] = useState<Supplier[]>(initialSuppliers);
    const order = start.order;
    const firstShop = order
        ? order.store_id
        : shops.length === 1
          ? shops[0].id
          : null;
    const firstSupplier = initialSuppliers.find(
        (s) => s.id === start.supplier_id,
    );
    const firstCurrency =
        firstSupplier?.currency && currencies.includes(firstSupplier.currency)
            ? firstSupplier.currency
            : baseCurrency;
    const rateFor = (storeId: string | null, currency: string): string =>
        currency === baseCurrency || storeId === null
            ? ''
            : (rates[storeId]?.[currency] ?? '');
    const form = useForm({
        id: uuidv7(),
        store_id: firstShop,
        supplier_id: start.supplier_id,
        supplier_invoice: '',
        invoice_date: '',
        currency: firstCurrency,
        rate: rateFor(firstShop, firstCurrency),
        note: '',
        purchase_order_id: order?.id ?? null,
        lines: (order?.lines ?? []).map((line): Line => ({
            variant_id: line.item.variant_id,
            pack_id: line.pack_id,
            quantity: line.quantity,
            unit_cost: '',
            supplier_code: line.supplier_code ?? '',
        })),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const [items, setItems] = useState<Record<string, Found>>(() =>
        Object.fromEntries(
            (order?.lines ?? []).map((line) => [
                line.item.variant_id,
                line.item,
            ]),
        ),
    );
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewed, setPreviewed] = useState<string | null>(null);
    const fingerprint = JSON.stringify({ ...form.data, id: null });
    const current = preview !== null && previewed === fingerprint;
    const foreign = form.data.currency !== baseCurrency;
    // SUP-09: while receiving an order, its shop and supplier stay.
    const onOrder = form.data.purchase_order_id !== null;

    useEffect(
        () =>
            router.on('flash', (event) => {
                const flash = (event as CustomEvent).detail?.flash;
                const data = flash?.receipt_preview as Preview | undefined;

                if (data) {
                    setPreview(data);
                }
            }),
        [],
    );

    const chooseShop = (storeId: string): void => {
        form.setData({
            ...form.data,
            store_id: storeId,
            rate: rateFor(storeId, form.data.currency),
        });
        // Levels found for another shop no longer apply.
        setItems((all) =>
            Object.fromEntries(
                Object.entries(all).map(([id, item]) => [
                    id,
                    { ...item, level: '' },
                ]),
            ),
        );
    };

    const chooseCurrency = (currency: string): void =>
        form.setData({
            ...form.data,
            currency,
            rate: rateFor(form.data.store_id, currency),
        });

    const chooseSupplier = (value: string, list = suppliers): void => {
        const supplier = list.find((s) => s.id === value);
        const currency =
            supplier?.currency && currencies.includes(supplier.currency)
                ? supplier.currency
                : form.data.currency;

        form.setData({
            ...form.data,
            supplier_id: supplier ? supplier.id : null,
            currency,
            rate:
                currency === form.data.currency
                    ? form.data.rate
                    : rateFor(form.data.store_id, currency),
        });
    };

    const add = (found: Found): void => {
        setItems((all) => ({ ...all, [found.variant_id]: found }));
        form.setData('lines', [
            ...form.data.lines,
            {
                variant_id: found.variant_id,
                pack_id: found.pack_id,
                quantity: '',
                unit_cost: '',
                supplier_code: found.supplier_code ?? '',
            },
        ]);
    };

    const change = (i: number, changes: Partial<Line>): void =>
        form.setData(
            'lines',
            form.data.lines.map((line, j) =>
                j === i ? { ...line, ...changes } : line,
            ),
        );

    const remove = (i: number): void =>
        form.setData(
            'lines',
            form.data.lines.filter((_, j) => j !== i),
        );

    const send = (url: string, options: object = {}): void => {
        form.transform((data) => ({
            ...data,
            supplier_invoice: data.supplier_invoice || null,
            invoice_date: data.invoice_date || null,
            rate: data.currency === baseCurrency ? null : data.rate || null,
            note: data.note || null,
            lines: data.lines.map((line) => ({
                ...line,
                supplier_code: line.supplier_code || null,
            })),
        }));
        form.post(url, options);
    };

    const review = (event: FormEvent): void => {
        event.preventDefault();
        setPreview(null);
        setPreviewed(fingerprint);
        send(receipts.preview.url(), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const save = (): void => send(receipts.store.url());

    const full = form.data.lines.length >= maxLines;
    const costColumn = t('backoffice.receipts.create.columns.cost', {
        currency: form.data.currency,
    });

    return (
        <>
            <Head title={t('backoffice.receipts.create.title')} />

            <form onSubmit={review} className="space-y-6">
                <Heading
                    title={t('backoffice.receipts.create.title')}
                    description={t('backoffice.receipts.create.description')}
                    hint={t('backoffice.receipts.cost_term')}
                />

                {order && onOrder && (
                    <Alert data-test="receive-order">
                        <Info />
                        <AlertDescription className="flex flex-wrap items-center gap-3">
                            <span>
                                {t('backoffice.receipts.create.from_order', {
                                    number: order.number,
                                    date: order.date,
                                })}
                            </span>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    form.setData('purchase_order_id', null)
                                }
                            >
                                {t('backoffice.receipts.create.without_order')}
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}
                <InputError message={errors.purchase_order_id} />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.receipts.create.delivery')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="receive-shop">
                                {t('backoffice.receipts.create.shop')}
                            </Label>
                            <Select
                                value={form.data.store_id ?? undefined}
                                onValueChange={chooseShop}
                                disabled={onOrder}
                            >
                                <SelectTrigger
                                    id="receive-shop"
                                    className="w-full"
                                    aria-invalid={errors.store_id !== undefined}
                                    data-test="receive-shop"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'backoffice.receipts.create.choose_shop',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {shops.map((shop) => (
                                        <SelectItem
                                            key={shop.id}
                                            value={shop.id}
                                        >
                                            {shop.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.store_id} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="receive-supplier">
                                {t('backoffice.receipts.create.supplier')}
                            </Label>
                            <div className="flex gap-2">
                                <Select
                                    value={form.data.supplier_id ?? NONE}
                                    onValueChange={(value) =>
                                        chooseSupplier(value)
                                    }
                                    disabled={onOrder}
                                >
                                    <SelectTrigger
                                        id="receive-supplier"
                                        className="w-full"
                                        aria-invalid={
                                            errors.supplier_id !== undefined
                                        }
                                        data-test="receive-supplier"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={NONE}>
                                            {t(
                                                'backoffice.receipts.create.no_supplier',
                                            )}
                                        </SelectItem>
                                        {suppliers.map((supplier) => (
                                            <SelectItem
                                                key={supplier.id}
                                                value={supplier.id}
                                            >
                                                {supplier.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {!onOrder && (
                                    <AddSupplierDialog
                                        onAdded={(supplier) => {
                                            const list = [
                                                ...suppliers,
                                                supplier,
                                            ].sort((a, b) =>
                                                a.name.localeCompare(b.name),
                                            );
                                            setSuppliers(list);
                                            chooseSupplier(supplier.id, list);
                                        }}
                                    />
                                )}
                            </div>
                            <InputError message={errors.supplier_id} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="receive-invoice">
                                {t('backoffice.receipts.create.invoice')}
                            </Label>
                            <Input
                                id="receive-invoice"
                                maxLength={64}
                                value={form.data.supplier_invoice}
                                onChange={(e) =>
                                    form.setData(
                                        'supplier_invoice',
                                        e.target.value,
                                    )
                                }
                                aria-invalid={
                                    errors.supplier_invoice !== undefined
                                }
                                data-test="receive-invoice"
                            />
                            <InputError message={errors.supplier_invoice} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="receive-invoice-date">
                                {t('backoffice.receipts.create.invoice_date')}
                            </Label>
                            <Input
                                id="receive-invoice-date"
                                type="date"
                                max={new Date().toISOString().slice(0, 10)}
                                value={form.data.invoice_date}
                                onChange={(e) =>
                                    form.setData('invoice_date', e.target.value)
                                }
                                aria-invalid={errors.invoice_date !== undefined}
                                data-test="receive-invoice-date"
                            />
                            <InputError message={errors.invoice_date} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="receive-currency">
                                {t('backoffice.receipts.create.currency')}
                            </Label>
                            <Select
                                value={form.data.currency}
                                onValueChange={chooseCurrency}
                            >
                                <SelectTrigger
                                    id="receive-currency"
                                    className="w-full"
                                    aria-invalid={errors.currency !== undefined}
                                    data-test="receive-currency"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {currencies.map((code) => (
                                        <SelectItem key={code} value={code}>
                                            {code}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.currency} />
                        </div>
                        {foreign && (
                            <div className="grid content-start gap-2">
                                <Label htmlFor="receive-rate">
                                    {t('backoffice.receipts.create.rate')}
                                </Label>
                                <Input
                                    id="receive-rate"
                                    inputMode="decimal"
                                    className="tabular-nums"
                                    value={form.data.rate}
                                    onChange={(e) =>
                                        form.setData(
                                            'rate',
                                            e.target.value.trim(),
                                        )
                                    }
                                    aria-invalid={errors.rate !== undefined}
                                    data-test="receive-rate"
                                />
                                <p className="text-[0.8125rem] text-muted-foreground">
                                    {t('backoffice.receipts.create.rate_hint', {
                                        currency: form.data.currency,
                                        base: baseCurrency,
                                    })}
                                </p>
                                <InputError message={errors.rate} />
                            </div>
                        )}
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="receive-note">
                                {t('backoffice.receipts.create.note')}
                            </Label>
                            <textarea
                                id="receive-note"
                                rows={2}
                                maxLength={500}
                                value={form.data.note}
                                onChange={(e) =>
                                    form.setData('note', e.target.value)
                                }
                                aria-invalid={errors.note !== undefined}
                                className="min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-[0.9375rem] shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive"
                                data-test="receive-note"
                            />
                            <InputError message={errors.note} />
                        </div>
                    </CardContent>
                </Card>

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.receipts.create.items')}
                        </h2>
                        {full ? (
                            <p className="text-[0.9375rem] text-muted-foreground">
                                {t('backoffice.receipts.create.max_lines', {
                                    max: maxLines,
                                })}
                            </p>
                        ) : (
                            <ItemSearch
                                storeId={form.data.store_id}
                                supplierId={form.data.supplier_id}
                                onChoose={add}
                            />
                        )}
                        <InputError message={errors.lines} />
                    </div>

                    {form.data.lines.length === 0 ? (
                        <p className="border-t px-6 py-10 text-center text-muted-foreground">
                            {t('backoffice.receipts.create.no_items')}
                        </p>
                    ) : (
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    {t(
                                        'backoffice.receipts.create.columns.item',
                                    )}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.receipts.create.columns.bought_as',
                                    )}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.receipts.create.columns.quantity',
                                    )}
                                </Th>
                                <Th>{costColumn}</Th>
                                <Th>
                                    {t(
                                        'backoffice.receipts.create.columns.code',
                                    )}
                                </Th>
                                <Th last>
                                    <span className="sr-only">
                                        {t('backoffice.table.actions')}
                                    </span>
                                </Th>
                            </TableHead>
                            <TableBody>
                                {form.data.lines.map((line, i) => (
                                    <LineRow
                                        key={i}
                                        i={i}
                                        line={line}
                                        item={items[line.variant_id]}
                                        errors={errors}
                                        costLabel={costColumn}
                                        onChange={(changes) =>
                                            change(i, changes)
                                        }
                                        onRemove={() => remove(i)}
                                    />
                                ))}
                            </TableBody>
                        </DataTable>
                    )}
                </Card>

                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        variant={current ? 'secondary' : 'default'}
                        disabled={
                            form.processing || form.data.lines.length === 0
                        }
                        data-test="receive-review"
                    >
                        {form.processing && !current ? (
                            <Spinner />
                        ) : (
                            <Calculator />
                        )}
                        {t('backoffice.receipts.create.review')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={receipts.index()}>
                            {t('backoffice.receipts.create.cancel')}
                        </Link>
                    </Button>
                    {!current && form.data.lines.length > 0 && (
                        <p className="text-[0.9375rem] text-muted-foreground">
                            {t('backoffice.receipts.create.review_first')}
                        </p>
                    )}
                </div>

                {current && preview && (
                    <ReviewCard
                        preview={preview}
                        canSeeCosts={canSeeCosts}
                        processing={form.processing}
                        onSave={save}
                    />
                )}
            </form>
        </>
    );
}

function LineRow({
    i,
    line,
    item,
    errors,
    costLabel,
    onChange,
    onRemove,
}: {
    i: number;
    line: Line;
    item: Found | undefined;
    errors: Record<string, string | undefined>;
    costLabel: string;
    onChange: (changes: Partial<Line>) => void;
    onRemove: () => void;
}) {
    const { t } = useTrans();
    const lineError =
        errors[`lines.${i}.variant_id`] ??
        errors[`lines.${i}.pack_id`] ??
        errors[`lines.${i}.quantity`] ??
        errors[`lines.${i}.unit_cost`] ??
        errors[`lines.${i}.supplier_code`];
    const packs = item?.packs ?? [];
    // A pack is counted in whole packs; single units in the item's unit.
    const whole = line.pack_id !== null || !item?.fractions;

    return (
        <TableRow data-test="receive-line">
            <Td first>
                <div className="font-medium">{item?.name}</div>
                <div className="font-mono text-[0.8125rem] text-muted-foreground">
                    {item?.sku}
                </div>
                {item?.level && (
                    <div className="text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.receipts.create.now', {
                            level: item.level,
                        })}
                    </div>
                )}
                <InputError message={lineError} />
            </Td>
            <Td>
                {packs.length === 0 ? (
                    <span className="text-muted-foreground">
                        {item && item.unit !== 'each'
                            ? t('backoffice.receipts.create.single', {
                                  unit: item.unit,
                              })
                            : t('backoffice.receipts.create.single_each')}
                    </span>
                ) : (
                    <Select
                        value={line.pack_id ?? SINGLE}
                        onValueChange={(value) =>
                            onChange({
                                pack_id: value === SINGLE ? null : value,
                            })
                        }
                    >
                        <SelectTrigger
                            className="w-44"
                            aria-label={t(
                                'backoffice.receipts.create.columns.bought_as',
                            )}
                            data-test={`line-pack-${i}`}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={SINGLE}>
                                {item && item.unit !== 'each'
                                    ? t('backoffice.receipts.create.single', {
                                          unit: item.unit,
                                      })
                                    : t(
                                          'backoffice.receipts.create.single_each',
                                      )}
                            </SelectItem>
                            {packs.map((pack) => (
                                <SelectItem key={pack.id} value={pack.id}>
                                    {t(
                                        'backoffice.receipts.create.pack_option',
                                        {
                                            pack: pack.name,
                                            factor: pack.factor,
                                        },
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                )}
            </Td>
            <Td>
                <Input
                    className="w-24 text-right tabular-nums"
                    inputMode={whole ? 'numeric' : 'decimal'}
                    value={line.quantity}
                    onChange={(e) =>
                        onChange({ quantity: e.target.value.trim() })
                    }
                    aria-label={t(
                        'backoffice.receipts.create.columns.quantity',
                    )}
                    aria-invalid={errors[`lines.${i}.quantity`] !== undefined}
                    data-test={`line-quantity-${i}`}
                />
            </Td>
            <Td>
                <Input
                    className="w-28 text-right tabular-nums"
                    inputMode="decimal"
                    value={line.unit_cost}
                    onChange={(e) =>
                        onChange({ unit_cost: e.target.value.trim() })
                    }
                    aria-label={costLabel}
                    aria-invalid={errors[`lines.${i}.unit_cost`] !== undefined}
                    data-test={`line-cost-${i}`}
                />
            </Td>
            <Td>
                <Input
                    className="w-32 font-mono"
                    maxLength={64}
                    value={line.supplier_code}
                    onChange={(e) =>
                        onChange({ supplier_code: e.target.value })
                    }
                    aria-label={t('backoffice.receipts.create.columns.code')}
                    data-test={`line-code-${i}`}
                />
            </Td>
            <Td last className="text-right">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={onRemove}
                    aria-label={t('backoffice.receipts.create.remove_line', {
                        name: item?.name ?? '',
                    })}
                >
                    <X />
                </Button>
            </Td>
        </TableRow>
    );
}

function ReviewCard({
    preview,
    canSeeCosts,
    processing,
    onSave,
}: {
    preview: Preview;
    canSeeCosts: boolean;
    processing: boolean;
    onSave: () => void;
}) {
    const { t } = useTrans();
    const base = preview.base_currency;
    const belowZero = preview.lines.some((line) => line.now.startsWith('-'));

    return (
        <Card className="gap-0 py-0" data-test="receive-preview">
            <CardHeader className="p-6">
                <CardTitle>
                    {t('backoffice.receipts.create.review_title')}
                </CardTitle>
                <CardDescription data-test="preview-total">
                    {preview.total_in_base !== null && preview.currency !== base
                        ? t('backoffice.receipts.create.review_total_in_base', {
                              currency: preview.currency,
                              total: preview.total,
                              base,
                              in_base: preview.total_in_base,
                          })
                        : t('backoffice.receipts.create.review_total', {
                              currency: preview.currency,
                              total: preview.total,
                          })}
                </CardDescription>
            </CardHeader>
            <DataTable>
                <TableHead>
                    <Th first>
                        {t('backoffice.receipts.create.columns.item')}
                    </Th>
                    <Th className="text-right">
                        {t('backoffice.receipts.create.columns.now')}
                    </Th>
                    <Th className="text-right">
                        {t('backoffice.receipts.create.columns.adds')}
                    </Th>
                    <Th className="text-right">
                        {t('backoffice.receipts.create.columns.after')}
                    </Th>
                    <Th last={!canSeeCosts} className="text-right">
                        {t('backoffice.receipts.create.columns.total', {
                            currency: preview.currency,
                        })}
                    </Th>
                    {canSeeCosts && (
                        <>
                            <Th className="text-right">
                                {t(
                                    'backoffice.receipts.create.columns.cost_now',
                                    { currency: base },
                                )}
                            </Th>
                            <Th last className="text-right">
                                {t(
                                    'backoffice.receipts.create.columns.cost_after',
                                    { currency: base },
                                )}
                            </Th>
                        </>
                    )}
                </TableHead>
                <TableBody>
                    {preview.lines.map((line, i) => (
                        <TableRow key={i} data-test="preview-line">
                            <Td first>
                                <div className="font-medium">{line.name}</div>
                                {line.pack && (
                                    <div className="text-[0.8125rem] text-muted-foreground">
                                        {line.quantity} × {line.pack}
                                    </div>
                                )}
                            </Td>
                            <Td
                                className={cn(
                                    'text-right tabular-nums',
                                    line.now.startsWith('-')
                                        ? 'text-destructive'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {line.now}
                            </Td>
                            <Td className="text-right font-medium text-success tabular-nums">
                                +{line.units}
                            </Td>
                            <Td
                                className={cn(
                                    'text-right font-medium tabular-nums',
                                    line.after.startsWith('-') &&
                                        'text-destructive',
                                )}
                            >
                                {line.after}
                            </Td>
                            <Td
                                last={!canSeeCosts}
                                className="text-right tabular-nums"
                            >
                                {line.total}
                            </Td>
                            {canSeeCosts && (
                                <>
                                    <Td className="text-right text-muted-foreground tabular-nums">
                                        {line.cost_now ?? '—'}
                                    </Td>
                                    <Td
                                        last
                                        className="text-right font-medium tabular-nums"
                                    >
                                        {line.cost_after ?? '—'}
                                    </Td>
                                </>
                            )}
                        </TableRow>
                    ))}
                </TableBody>
            </DataTable>
            <div className="flex flex-wrap items-center gap-3 border-t px-6 py-4">
                {canSeeCosts && belowZero && (
                    <p className="text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.receipts.create.review_below_zero')}
                    </p>
                )}
                <Button
                    type="button"
                    className="sm:ml-auto"
                    onClick={onSave}
                    disabled={processing}
                    data-test="receive-save"
                >
                    {processing && <Spinner />}
                    {t('backoffice.receipts.create.save')}
                </Button>
            </div>
        </Card>
    );
}

/**
 * Adds a supplier without leaving the delivery: only the name is asked
 * for. The server answers with the new supplier, which is then chosen.
 */
function AddSupplierDialog({
    onAdded,
}: {
    onAdded: (supplier: Supplier) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '', from_receipt: true });
    const added = useRef(onAdded);

    useEffect(() => {
        added.current = onAdded;
    }, [onAdded]);

    useEffect(
        () =>
            router.on('flash', (event) => {
                const flash = (event as CustomEvent).detail?.flash;
                const created = flash?.created_supplier as Supplier | undefined;

                if (created) {
                    added.current(created);
                }
            }),
        [],
    );

    const submit = (event: FormEvent): void => {
        // The dialog's form sits inside the delivery's form.
        event.preventDefault();
        event.stopPropagation();
        form.post(suppliersRoutes.store.url(), {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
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
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    aria-label={t('backoffice.receipts.create.add_supplier')}
                    title={t('backoffice.receipts.create.add_supplier')}
                    data-test="add-supplier"
                >
                    <Plus />
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t(
                                'backoffice.receipts.create.supplier_dialog.title',
                            )}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'backoffice.receipts.create.supplier_dialog.description',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="new-supplier-name">
                            {t('backoffice.suppliers.form.name')}
                        </Label>
                        <Input
                            id="new-supplier-name"
                            required
                            maxLength={120}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            data-test="new-supplier-name"
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            data-test="new-supplier-save"
                        >
                            {form.processing && <Spinner />}
                            {t(
                                'backoffice.receipts.create.supplier_dialog.save',
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Finds items that keep stock by name, SKU, barcode or the supplier's
 * code, with each one's level in the chosen shop. An older answer is
 * dropped. An item can be added again, bought in another pack.
 */
function ItemSearch({
    storeId,
    supplierId,
    onChoose,
}: {
    storeId: string | null;
    supplierId: string | null;
    onChoose: (item: Found) => void;
}) {
    const { t } = useTrans();
    const [q, setQ] = useState('');
    const [found, setFound] = useState<Found[]>([]);
    const [loading, setLoading] = useState(false);
    const term = q.trim();
    const ready = storeId !== null && term.length >= MIN_QUERY;

    useEffect(() => {
        if (!ready) {
            setFound([]);
            setLoading(false);

            return;
        }

        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(() => {
            const query: Record<string, string> = {
                q: term,
                store_id: storeId,
            };

            if (supplierId) {
                query.supplier_id = supplierId;
            }

            fetch(receipts.lookup.url({ query }), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((response) =>
                    response.ok ? response.json() : { items: [] },
                )
                .then((body: { items?: Found[] }) => {
                    setFound(body.items ?? []);
                    setLoading(false);
                })
                .catch((error: unknown) => {
                    if (
                        !(
                            error instanceof DOMException &&
                            error.name === 'AbortError'
                        )
                    ) {
                        setFound([]);
                        setLoading(false);
                    }
                });
        }, 200);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [ready, term, storeId, supplierId]);

    return (
        <div className="space-y-2">
            <Input
                icon={Search}
                type="search"
                className="sm:max-w-md"
                placeholder={t('backoffice.receipts.create.find')}
                aria-label={t('backoffice.receipts.create.find')}
                value={q}
                onChange={(e) => setQ(e.target.value)}
                disabled={storeId === null}
                data-test="receive-find"
            />
            {ready && (
                <div
                    className="overflow-hidden rounded-md border sm:max-w-md"
                    aria-live="polite"
                >
                    {loading ? (
                        <p className="flex items-center gap-2 px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            <Spinner />
                            {t('backoffice.receipts.create.searching')}
                        </p>
                    ) : found.length === 0 ? (
                        <p className="px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            {t('backoffice.receipts.create.nothing_found', {
                                q: term,
                            })}
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {found.map((item) => (
                                <li key={item.variant_id}>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onChoose(item);
                                            setQ('');
                                        }}
                                        className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left transition-colors hover:bg-muted/60"
                                        data-test="found-item"
                                    >
                                        <span className="min-w-0">
                                            <span className="block truncate font-medium">
                                                {item.name}
                                            </span>
                                            <span className="block font-mono text-[0.8125rem] text-muted-foreground">
                                                {item.sku}
                                            </span>
                                        </span>
                                        <span className="shrink-0 text-[0.8125rem] text-muted-foreground">
                                            {t(
                                                'backoffice.receipts.create.now',
                                                {
                                                    level: item.level,
                                                },
                                            )}
                                        </span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

ReceiveStock.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.receipts.title', href: receipts.index() },
    ],
};
