import { Head, Link, router, useForm } from '@inertiajs/react';
import { MessageCircle, Search, X } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import { uuidv7 } from '@/lib/uuid';
import { index as stockIndex } from '@/routes/business/stock';
import orders from '@/routes/business/stock/orders';
import receipts from '@/routes/business/stock/receipts';
import suppliersRoutes from '@/routes/business/suppliers';

type Pack = { id: string; name: string; factor: string };

/** An item on the form: suggested, or found by the search. */
type Item = {
    variant_id: string;
    name: string;
    sku: string | null;
    unit: string;
    fractions: boolean;
    /** In the chosen shop. */
    level: string;
    packs: Pack[];
    supplier_code: string | null;
    status?: 'below_zero' | 'out' | 'low' | null;
    low_at?: string | null;
    /** The item's other suppliers, latest first. */
    others?: { name: string; last_at: string }[];
};

type Suggestion = Item & {
    /** The pack and quantity last received from this supplier. */
    pack_id: string | null;
    quantity: string | null;
};

type Found = Item & { pack_id: string | null };

type Row = {
    item: Item;
    ticked: boolean;
    pack_id: string | null;
    quantity: string;
};

type Supplier = { id: string; name: string; whatsapp: string | null };

type Props = {
    shops: { id: string; name: string; code: string }[];
    suppliers: Supplier[];
    start: { supplier_id: string | null; store_id: string | null };
    suggestions: Suggestion[];
    maxLines: number;
};

/** Items are looked up from this many characters. */
const MIN_QUERY = 2;

/** The Select value for single units, not a pack. */
const SINGLE = 'single';

/**
 * SUP-09, ADR 0028 part 10: an order list for one supplier and one shop.
 * What the supplier has sold the business that is low, out or below zero in
 * the shop comes ticked, in the pack and quantity last received; any item
 * can be unticked, changed or added. Saving numbers the order and shows it
 * with its WhatsApp message. No prices. The form makes its own id, so
 * saving twice saves once.
 */
export default function OrderFromSupplier(props: Props) {
    // A new supplier or shop starts a new list.
    return (
        <OrderForm
            key={`${props.start.supplier_id}:${props.start.store_id}`}
            {...props}
        />
    );
}

function OrderForm({ shops, suppliers, start, suggestions, maxLines }: Props) {
    const { t } = useTrans();
    const form = useForm({
        id: uuidv7(),
        store_id: start.store_id,
        supplier_id: start.supplier_id,
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const [rows, setRows] = useState<Row[]>(() =>
        suggestions.map((item) => ({
            item,
            ticked: true,
            pack_id: item.pack_id,
            quantity: item.quantity ?? '',
        })),
    );
    const supplier = suppliers.find((s) => s.id === start.supplier_id);
    const shop = shops.find((s) => s.id === start.store_id);
    const chosen = supplier !== undefined && shop !== undefined;
    const ticked = rows.filter((row) => row.ticked);
    const full = rows.length >= maxLines;

    const choose = (changes: Partial<Props['start']>): void =>
        router.get(
            orders.create({ query: { ...start, ...changes } }),
            {},
            { preserveScroll: true },
        );

    const change = (i: number, changes: Partial<Row>): void =>
        setRows((all) =>
            all.map((row, j) => (j === i ? { ...row, ...changes } : row)),
        );

    const add = (found: Found): void =>
        setRows((all) => [
            ...all,
            {
                item: found,
                ticked: true,
                pack_id: found.pack_id,
                quantity: '',
            },
        ]);

    const remove = (i: number): void =>
        setRows((all) => all.filter((_, j) => j !== i));

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            note: data.note.trim() || null,
            lines: ticked.map((row) => ({
                variant_id: row.item.variant_id,
                pack_id: row.pack_id,
                quantity: row.quantity,
            })),
        }));
        form.post(orders.store.url());
    };

    return (
        <>
            <Head title={t('backoffice.orders.create.title')} />

            <form onSubmit={submit} className="space-y-6">
                <Heading
                    title={t('backoffice.orders.create.title')}
                    description={t('backoffice.orders.create.description')}
                    hint={t('backoffice.orders.create.no_prices')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.orders.create.order')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="order-supplier">
                                {t('backoffice.orders.create.supplier')}
                            </Label>
                            <Select
                                value={start.supplier_id ?? undefined}
                                onValueChange={(value) =>
                                    choose({ supplier_id: value })
                                }
                            >
                                <SelectTrigger
                                    id="order-supplier"
                                    aria-invalid={
                                        errors.supplier_id !== undefined
                                    }
                                    data-test="order-supplier"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'backoffice.orders.create.choose_supplier',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {suppliers.map((s) => (
                                        <SelectItem key={s.id} value={s.id}>
                                            {s.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {supplier && (
                                <p
                                    className="text-[0.8125rem] text-muted-foreground"
                                    data-test="order-whatsapp"
                                >
                                    {supplier.whatsapp ? (
                                        t(
                                            'backoffice.orders.create.whatsapp_to',
                                            { number: supplier.whatsapp },
                                        )
                                    ) : (
                                        <Link
                                            href={suppliersRoutes.edit(
                                                supplier.id,
                                            )}
                                            className="hover:text-primary hover:underline"
                                        >
                                            {t(
                                                'backoffice.orders.create.no_whatsapp',
                                                { name: supplier.name },
                                            )}
                                        </Link>
                                    )}
                                </p>
                            )}
                            <InputError message={errors.supplier_id} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="order-shop">
                                {t('backoffice.orders.create.shop')}
                            </Label>
                            <Select
                                value={start.store_id ?? undefined}
                                onValueChange={(value) =>
                                    choose({ store_id: value })
                                }
                            >
                                <SelectTrigger
                                    id="order-shop"
                                    aria-invalid={errors.store_id !== undefined}
                                    data-test="order-shop"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'backoffice.orders.create.choose_shop',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {shops.map((s) => (
                                        <SelectItem key={s.id} value={s.id}>
                                            {s.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.store_id} />
                        </div>
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="order-note">
                                {t('backoffice.orders.create.note')}
                            </Label>
                            <Input
                                id="order-note"
                                maxLength={300}
                                value={form.data.note}
                                placeholder={t(
                                    'backoffice.orders.create.note_placeholder',
                                )}
                                onChange={(e) =>
                                    form.setData('note', e.target.value)
                                }
                                aria-invalid={errors.note !== undefined}
                                data-test="order-note"
                            />
                            <InputError message={errors.note} />
                        </div>
                    </CardContent>
                </Card>

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.orders.create.items')}
                        </h2>
                        <p className="text-[0.9375rem] text-muted-foreground">
                            {!chosen
                                ? t('backoffice.orders.create.choose_first')
                                : suggestions.length > 0
                                  ? t('backoffice.orders.create.suggested', {
                                        supplier: supplier.name,
                                        shop: shop.name,
                                    })
                                  : t(
                                        'backoffice.orders.create.no_suggestions',
                                        {
                                            supplier: supplier.name,
                                            shop: shop.name,
                                        },
                                    )}
                        </p>
                        {chosen &&
                            (full ? (
                                <p className="text-[0.9375rem] text-muted-foreground">
                                    {t('backoffice.orders.create.max_lines', {
                                        max: maxLines,
                                    })}
                                </p>
                            ) : (
                                <ItemSearch
                                    storeId={shop.id}
                                    supplierId={supplier.id}
                                    onChoose={add}
                                />
                            ))}
                        <InputError message={errors.lines} />
                    </div>

                    {rows.length > 0 && (
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    <span className="sr-only">
                                        {t(
                                            'backoffice.orders.create.columns.item',
                                        )}
                                    </span>
                                </Th>
                                <Th>
                                    {t('backoffice.orders.create.columns.item')}
                                </Th>
                                <Th className="text-right">
                                    {t(
                                        'backoffice.orders.create.columns.stock',
                                    )}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.orders.create.columns.order_as',
                                    )}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.orders.create.columns.quantity',
                                    )}
                                </Th>
                                <Th last>
                                    <span className="sr-only">
                                        {t('backoffice.table.actions')}
                                    </span>
                                </Th>
                            </TableHead>
                            <TableBody>
                                {rows.map((row, i) => {
                                    // Errors name the line's place among the ticked ones.
                                    const at = ticked.indexOf(row);

                                    return (
                                        <LineRow
                                            key={`${row.item.variant_id}:${i}`}
                                            row={row}
                                            i={i}
                                            error={
                                                at < 0
                                                    ? undefined
                                                    : (errors[
                                                          `lines.${at}.variant_id`
                                                      ] ??
                                                      errors[
                                                          `lines.${at}.pack_id`
                                                      ] ??
                                                      errors[
                                                          `lines.${at}.quantity`
                                                      ])
                                            }
                                            onChange={(changes) =>
                                                change(i, changes)
                                            }
                                            onRemove={() => remove(i)}
                                        />
                                    );
                                })}
                            </TableBody>
                        </DataTable>
                    )}
                </Card>

                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        disabled={
                            form.processing || !chosen || ticked.length === 0
                        }
                        data-test="order-send"
                    >
                        {form.processing ? <Spinner /> : <MessageCircle />}
                        {t('backoffice.orders.create.send')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={orders.index()}>
                            {t('backoffice.orders.create.cancel')}
                        </Link>
                    </Button>
                    <p className="text-[0.9375rem] text-muted-foreground">
                        {ticked.length === 0 && chosen
                            ? t('backoffice.orders.create.no_lines')
                            : t('backoffice.orders.create.count', {
                                  count: ticked.length,
                              })}
                    </p>
                </div>
            </form>
        </>
    );
}

function LineRow({
    row,
    i,
    error,
    onChange,
    onRemove,
}: {
    row: Row;
    i: number;
    error: string | undefined;
    onChange: (changes: Partial<Row>) => void;
    onRemove: () => void;
}) {
    const { t } = useTrans();
    const { item } = row;
    const single =
        item.unit !== 'each'
            ? t('backoffice.orders.create.single', { unit: item.unit })
            : t('backoffice.orders.create.single_each');
    // A pack is counted in whole packs; single units in the item's unit.
    const whole = row.pack_id !== null || !item.fractions;

    return (
        <TableRow
            data-test="order-line"
            className={row.ticked ? undefined : 'opacity-60'}
        >
            <Td first className="w-10">
                <Checkbox
                    checked={row.ticked}
                    onCheckedChange={(checked) =>
                        onChange({ ticked: checked === true })
                    }
                    aria-label={t('backoffice.orders.create.include', {
                        name: item.name,
                    })}
                    data-test={`line-tick-${i}`}
                />
            </Td>
            <Td>
                <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{item.name}</span>
                    {item.status && (
                        <Badge
                            variant={
                                item.status === 'low'
                                    ? 'warning'
                                    : 'destructive'
                            }
                        >
                            {t(
                                `backoffice.orders.create.status.${item.status}`,
                            )}
                        </Badge>
                    )}
                </div>
                {(item.sku || item.supplier_code) && (
                    <div className="text-[0.8125rem] text-muted-foreground">
                        {item.sku && (
                            <span className="font-mono">{item.sku}</span>
                        )}
                        {item.sku && item.supplier_code && ' · '}
                        {item.supplier_code &&
                            t('backoffice.orders.create.code', {
                                code: item.supplier_code,
                            })}
                    </div>
                )}
                {item.others?.map((other) => (
                    <div
                        key={other.name}
                        className="text-[0.8125rem] text-muted-foreground"
                    >
                        {t('backoffice.orders.create.also_from', {
                            supplier: other.name,
                            date: other.last_at,
                        })}
                    </div>
                ))}
                <InputError message={error} />
            </Td>
            <Td className="text-right tabular-nums">
                {item.level}
                {item.low_at && (
                    <div className="text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.orders.create.low_at', {
                            level: item.low_at,
                        })}
                    </div>
                )}
            </Td>
            <Td>
                {item.packs.length === 0 ? (
                    <span className="text-muted-foreground">{single}</span>
                ) : (
                    <Select
                        value={row.pack_id ?? SINGLE}
                        onValueChange={(value) =>
                            onChange({
                                pack_id: value === SINGLE ? null : value,
                            })
                        }
                    >
                        <SelectTrigger
                            className="w-44"
                            aria-label={t(
                                'backoffice.orders.create.columns.order_as',
                            )}
                            data-test={`line-pack-${i}`}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={SINGLE}>{single}</SelectItem>
                            {item.packs.map((pack) => (
                                <SelectItem key={pack.id} value={pack.id}>
                                    {t('backoffice.orders.create.pack_option', {
                                        pack: pack.name,
                                        factor: pack.factor,
                                    })}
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
                    value={row.quantity}
                    onChange={(e) =>
                        onChange({
                            quantity: e.target.value.trim(),
                            ticked: true,
                        })
                    }
                    aria-label={t('backoffice.orders.create.columns.quantity')}
                    aria-invalid={error !== undefined}
                    data-test={`line-quantity-${i}`}
                />
            </Td>
            <Td last className="text-right">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={onRemove}
                    aria-label={t('backoffice.orders.create.remove_line', {
                        name: item.name,
                    })}
                >
                    <X />
                </Button>
            </Td>
        </TableRow>
    );
}

/**
 * Finds items that keep stock by name, SKU, barcode or the supplier's
 * code, with each one's level in the chosen shop (the Receive stock
 * lookup). An older answer is dropped.
 */
function ItemSearch({
    storeId,
    supplierId,
    onChoose,
}: {
    storeId: string;
    supplierId: string;
    onChoose: (item: Found) => void;
}) {
    const { t } = useTrans();
    const [q, setQ] = useState('');
    const [found, setFound] = useState<Found[]>([]);
    const [loading, setLoading] = useState(false);
    const term = q.trim();
    const ready = term.length >= MIN_QUERY;

    useEffect(() => {
        if (!ready) {
            setFound([]);
            setLoading(false);

            return;
        }

        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(() => {
            fetch(
                receipts.lookup.url({
                    query: {
                        q: term,
                        store_id: storeId,
                        supplier_id: supplierId,
                    },
                }),
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                },
            )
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
                placeholder={t('backoffice.orders.create.find')}
                aria-label={t('backoffice.orders.create.find')}
                value={q}
                onChange={(e) => setQ(e.target.value)}
                data-test="order-find"
            />
            {ready && (
                <div
                    className="overflow-hidden rounded-md border sm:max-w-md"
                    aria-live="polite"
                >
                    {loading ? (
                        <p className="flex items-center gap-2 px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            <Spinner />
                            {t('backoffice.orders.create.searching')}
                        </p>
                    ) : found.length === 0 ? (
                        <p className="px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            {t('backoffice.orders.create.nothing_found', {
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
                                        <span className="shrink-0 text-[0.8125rem] text-muted-foreground tabular-nums">
                                            {item.level}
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

OrderFromSupplier.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.orders.title', href: orders.index() },
    ],
};
