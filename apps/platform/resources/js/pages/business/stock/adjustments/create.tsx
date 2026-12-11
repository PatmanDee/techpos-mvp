import { Head, Link, router, useForm } from '@inertiajs/react';
import { Calculator, Search, X } from 'lucide-react';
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
import { signed } from '@/components/stock/stock-status';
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
import { cn } from '@/lib/utils';
import { uuidv7 } from '@/lib/uuid';
import { index as stockIndex, lookup } from '@/routes/business/stock';
import adjustmentRoutes from '@/routes/business/stock/adjustments';

type Mode = 'add' | 'remove' | 'set';

type Reason = {
    value: string;
    label: string;
    modes: Mode[];
    needs_note: boolean;
};

type Found = {
    variant_id: string;
    name: string;
    sku: string;
    unit: string;
    fractions: boolean;
    /** In the chosen shop when found. */
    level: string;
};

type Item = Omit<Found, 'level'> & { level: string | null };

type Line = { variant_id: string; mode: Mode; quantity: string };

type Preview = {
    lines: {
        variant_id: string;
        name: string;
        sku: string;
        unit: string;
        now: string;
        change: string;
        after: string;
        value: string | null;
    }[];
    value: string | null;
    uncosted: number;
    currency: string;
};

type Props = {
    shops: { id: string; name: string; code: string }[];
    reasons: Reason[];
    /** The item the person came from, put on the list to start. */
    start: {
        variant_id: string;
        name: string;
        sku: string;
        unit: string;
    } | null;
    maxLines: number;
    canSeeCosts: boolean;
    baseCurrency: string;
};

/** Items are looked up from this many characters. */
const MIN_QUERY = 2;

/** The mode a new line starts with: the count for opening stock. */
function firstMode(reason: Reason | undefined): Mode {
    if (!reason) {
        return 'remove';
    }

    return reason.value === 'opening' && reason.modes.includes('set')
        ? 'set'
        : reason.modes.includes('remove')
          ? 'remove'
          : reason.modes[0];
}

/**
 * INV-03, INV-04, ADR 0027: adjust stock in one shop. Choose the shop and
 * the reason, add items, and say for each whether stock is added, taken
 * out or counted. A review shows each level now and after, and saves
 * nothing; the adjustment is saved only after a review of the same lines.
 * The form makes its own id, so saving twice saves once.
 */
export default function AdjustStock({
    shops,
    reasons,
    start,
    maxLines,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        id: uuidv7(),
        store_id: shops.length === 1 ? shops[0].id : (null as string | null),
        reason: null as string | null,
        note: '',
        lines: (start
            ? [{ variant_id: start.variant_id, mode: 'remove', quantity: '' }]
            : []) as Line[],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const [items, setItems] = useState<Record<string, Item>>(() =>
        start
            ? {
                  [start.variant_id]: {
                      ...start,
                      fractions: start.unit !== 'each',
                      level: null,
                  },
              }
            : {},
    );
    const reason = reasons.find((r) => r.value === form.data.reason);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewed, setPreviewed] = useState<string | null>(null);
    const fingerprint = JSON.stringify({ ...form.data, id: null });
    const current = preview !== null && previewed === fingerprint;

    useEffect(
        () =>
            router.on('flash', (event) => {
                const flash = (event as CustomEvent).detail?.flash;
                const data = flash?.adjustment_preview as Preview | undefined;

                if (data) {
                    setPreview(data);
                }
            }),
        [],
    );

    const chooseShop = (storeId: string): void => {
        form.setData('store_id', storeId);
        // Levels found for another shop no longer apply.
        setItems((all) =>
            Object.fromEntries(
                Object.entries(all).map(([id, item]) => [
                    id,
                    { ...item, level: null },
                ]),
            ),
        );
    };

    const chooseReason = (value: string): void => {
        const next = reasons.find((r) => r.value === value);

        form.setData({
            ...form.data,
            reason: value,
            lines: form.data.lines.map((line) =>
                next && !next.modes.includes(line.mode)
                    ? { ...line, mode: firstMode(next) }
                    : line,
            ),
        });
    };

    const add = (found: Found): void => {
        if (form.data.lines.some((l) => l.variant_id === found.variant_id)) {
            return;
        }

        setItems((all) => ({ ...all, [found.variant_id]: found }));
        form.setData('lines', [
            ...form.data.lines,
            {
                variant_id: found.variant_id,
                mode: firstMode(reason),
                quantity: '',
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

    const review = (event: FormEvent): void => {
        event.preventDefault();
        setPreview(null);
        setPreviewed(fingerprint);
        form.post(adjustmentRoutes.preview.url(), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const save = (): void => {
        form.post(adjustmentRoutes.store.url());
    };

    const full = form.data.lines.length >= maxLines;

    return (
        <>
            <Head title={t('backoffice.stock.create.title')} />

            <form onSubmit={review} className="space-y-6">
                <Heading
                    title={t('backoffice.stock.create.title')}
                    description={t('backoffice.stock.create.description')}
                    hint={t('backoffice.stock.create.hint')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.stock.create.what_happened')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6 md:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="adjust-shop">
                                {t('backoffice.stock.create.shop')}
                            </Label>
                            <Select
                                value={form.data.store_id ?? undefined}
                                onValueChange={chooseShop}
                            >
                                <SelectTrigger
                                    id="adjust-shop"
                                    className="w-full"
                                    aria-invalid={errors.store_id !== undefined}
                                    data-test="adjust-shop"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'backoffice.stock.create.choose_shop',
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
                            <Label htmlFor="adjust-reason">
                                {t('backoffice.stock.create.reason')}
                            </Label>
                            <Select
                                value={form.data.reason ?? undefined}
                                onValueChange={chooseReason}
                            >
                                <SelectTrigger
                                    id="adjust-reason"
                                    className="w-full"
                                    aria-invalid={errors.reason !== undefined}
                                    data-test="adjust-reason"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'backoffice.stock.create.choose_reason',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {reasons.map((r) => (
                                        <SelectItem
                                            key={r.value}
                                            value={r.value}
                                        >
                                            {r.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {reason && (
                                <p className="text-[0.8125rem] text-muted-foreground">
                                    {t(
                                        `backoffice.stock.create.reason_hints.${reason.value}`,
                                    )}
                                </p>
                            )}
                            <InputError message={errors.reason} />
                        </div>
                        <div className="grid gap-2 md:col-span-2">
                            <Label htmlFor="adjust-note">
                                {reason?.needs_note
                                    ? t('backoffice.stock.create.note')
                                    : t(
                                          'backoffice.stock.create.note_optional',
                                      )}
                            </Label>
                            <textarea
                                id="adjust-note"
                                rows={2}
                                maxLength={500}
                                value={form.data.note}
                                onChange={(e) =>
                                    form.setData('note', e.target.value)
                                }
                                placeholder={t(
                                    'backoffice.stock.create.note_placeholder',
                                )}
                                aria-invalid={errors.note !== undefined}
                                className="min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-[0.9375rem] shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive"
                                data-test="adjust-note"
                            />
                            <InputError message={errors.note} />
                        </div>
                    </CardContent>
                </Card>

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.stock.create.items')}
                        </h2>
                        {full ? (
                            <p className="text-[0.9375rem] text-muted-foreground">
                                {t('backoffice.stock.create.max_lines', {
                                    max: maxLines,
                                })}
                            </p>
                        ) : (
                            <ItemSearch
                                storeId={form.data.store_id}
                                chosen={form.data.lines.map(
                                    (l) => l.variant_id,
                                )}
                                onChoose={add}
                            />
                        )}
                        <InputError message={errors.lines} />
                    </div>

                    {form.data.lines.length === 0 ? (
                        <p className="border-t px-6 py-10 text-center text-muted-foreground">
                            {t('backoffice.stock.create.no_items')}
                        </p>
                    ) : (
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    {t('backoffice.stock.create.columns.item')}
                                </Th>
                                <Th className="text-right">
                                    {t('backoffice.stock.create.columns.now')}
                                </Th>
                                <Th>
                                    {t('backoffice.stock.create.columns.how')}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.stock.create.columns.quantity',
                                    )}
                                </Th>
                                <Th last>
                                    <span className="sr-only">
                                        {t('backoffice.table.actions')}
                                    </span>
                                </Th>
                            </TableHead>
                            <TableBody>
                                {form.data.lines.map((line, i) => {
                                    const item = items[line.variant_id];
                                    const modes = reason?.modes ?? [
                                        'add',
                                        'remove',
                                        'set',
                                    ];
                                    const lineError =
                                        errors[`lines.${i}.variant_id`] ??
                                        errors[`lines.${i}.mode`] ??
                                        errors[`lines.${i}.quantity`];

                                    return (
                                        <TableRow
                                            key={line.variant_id}
                                            data-test="adjust-line"
                                        >
                                            <Td first>
                                                <div className="font-medium">
                                                    {item?.name}
                                                </div>
                                                <div className="font-mono text-[0.8125rem] text-muted-foreground">
                                                    {item?.sku}
                                                </div>
                                                <InputError
                                                    message={lineError}
                                                />
                                            </Td>
                                            <Td className="text-right whitespace-nowrap text-muted-foreground tabular-nums">
                                                {item?.level ?? '—'}
                                            </Td>
                                            <Td>
                                                <Select
                                                    value={line.mode}
                                                    onValueChange={(mode) =>
                                                        change(i, {
                                                            mode: mode as Mode,
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger
                                                        className="w-48"
                                                        aria-label={t(
                                                            'backoffice.stock.create.columns.how',
                                                        )}
                                                        data-test={`line-mode-${i}`}
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {modes.map((mode) => (
                                                            <SelectItem
                                                                key={mode}
                                                                value={mode}
                                                            >
                                                                {t(
                                                                    `backoffice.stock.modes.${mode}`,
                                                                )}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </Td>
                                            <Td>
                                                <div className="flex items-center gap-2">
                                                    <Input
                                                        className="w-28 text-right tabular-nums"
                                                        inputMode={
                                                            item?.fractions
                                                                ? 'decimal'
                                                                : 'numeric'
                                                        }
                                                        value={line.quantity}
                                                        onChange={(e) =>
                                                            change(i, {
                                                                quantity:
                                                                    e.target.value.trim(),
                                                            })
                                                        }
                                                        aria-label={t(
                                                            'backoffice.stock.create.columns.quantity',
                                                        )}
                                                        aria-invalid={
                                                            errors[
                                                                `lines.${i}.quantity`
                                                            ] !== undefined
                                                        }
                                                        data-test={`line-quantity-${i}`}
                                                    />
                                                    {item &&
                                                        item.unit !==
                                                            'each' && (
                                                            <span className="text-[0.8125rem] text-muted-foreground">
                                                                {item.unit}
                                                            </span>
                                                        )}
                                                </div>
                                            </Td>
                                            <Td last className="text-right">
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    onClick={() => remove(i)}
                                                    aria-label={t(
                                                        'backoffice.stock.create.remove_line',
                                                        {
                                                            name:
                                                                item?.name ??
                                                                '',
                                                        },
                                                    )}
                                                >
                                                    <X />
                                                </Button>
                                            </Td>
                                        </TableRow>
                                    );
                                })}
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
                        data-test="adjust-review"
                    >
                        {form.processing && !current ? (
                            <Spinner />
                        ) : (
                            <Calculator />
                        )}
                        {t('backoffice.stock.create.review')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={adjustmentRoutes.index()}>
                            {t('backoffice.stock.create.cancel')}
                        </Link>
                    </Button>
                    {!current && form.data.lines.length > 0 && (
                        <p className="text-[0.9375rem] text-muted-foreground">
                            {t('backoffice.stock.create.review_first')}
                        </p>
                    )}
                </div>

                {current && preview && (
                    <Card className="gap-0 py-0" data-test="adjust-preview">
                        <CardHeader className="p-6">
                            <CardTitle>
                                {t('backoffice.stock.create.review_title')}
                            </CardTitle>
                            {canSeeCosts && preview.value !== null && (
                                <CardDescription>
                                    {t('backoffice.stock.create.review_value', {
                                        currency: baseCurrency,
                                        value: preview.value,
                                    })}
                                </CardDescription>
                            )}
                        </CardHeader>
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    {t('backoffice.stock.create.columns.item')}
                                </Th>
                                <Th className="text-right">
                                    {t('backoffice.stock.create.columns.now')}
                                </Th>
                                <Th className="text-right">
                                    {t(
                                        'backoffice.stock.create.columns.change',
                                    )}
                                </Th>
                                <Th last={!canSeeCosts} className="text-right">
                                    {t('backoffice.stock.create.columns.after')}
                                </Th>
                                {canSeeCosts && (
                                    <Th last className="text-right">
                                        {t(
                                            'backoffice.stock.create.columns.value',
                                            { currency: baseCurrency },
                                        )}
                                    </Th>
                                )}
                            </TableHead>
                            <TableBody>
                                {preview.lines.map((line) => (
                                    <TableRow
                                        key={line.variant_id}
                                        data-test="preview-line"
                                    >
                                        <Td first className="font-medium">
                                            {line.name}
                                        </Td>
                                        <Td className="text-right text-muted-foreground tabular-nums">
                                            {line.now}
                                        </Td>
                                        <Td
                                            className={cn(
                                                'text-right font-medium tabular-nums',
                                                line.change.startsWith('-')
                                                    ? 'text-destructive'
                                                    : line.change === '0'
                                                      ? 'text-muted-foreground'
                                                      : 'text-success',
                                            )}
                                        >
                                            {signed(line.change)}
                                        </Td>
                                        <Td
                                            last={!canSeeCosts}
                                            className={cn(
                                                'text-right font-medium tabular-nums',
                                                line.after.startsWith('-') &&
                                                    'text-destructive',
                                            )}
                                        >
                                            {line.after}
                                        </Td>
                                        {canSeeCosts && (
                                            <Td
                                                last
                                                className="text-right tabular-nums"
                                            >
                                                {line.value ?? '—'}
                                            </Td>
                                        )}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </DataTable>
                        <div className="flex flex-wrap items-center gap-3 border-t px-6 py-4">
                            {canSeeCosts && preview.uncosted > 0 && (
                                <p className="text-[0.8125rem] text-muted-foreground">
                                    {t(
                                        'backoffice.stock.create.review_uncosted',
                                        {
                                            count: preview.uncosted,
                                        },
                                    )}
                                </p>
                            )}
                            <Button
                                type="button"
                                className="sm:ml-auto"
                                onClick={save}
                                disabled={form.processing}
                                data-test="adjust-save"
                            >
                                {form.processing && <Spinner />}
                                {t('backoffice.stock.create.save')}
                            </Button>
                        </div>
                    </Card>
                )}
            </form>
        </>
    );
}

/**
 * Finds items that keep stock by name, SKU or barcode, with each one's
 * level in the chosen shop. An older answer is dropped.
 */
function ItemSearch({
    storeId,
    chosen,
    onChoose,
}: {
    storeId: string | null;
    chosen: string[];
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
            fetch(lookup.url({ query: { q: term, store_id: storeId } }), {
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
    }, [ready, term, storeId]);

    return (
        <div className="space-y-2">
            <Input
                icon={Search}
                type="search"
                className="sm:max-w-md"
                placeholder={t('backoffice.stock.create.find')}
                aria-label={t('backoffice.stock.create.find')}
                value={q}
                onChange={(e) => setQ(e.target.value)}
                disabled={storeId === null}
                data-test="adjust-find"
            />
            {ready && (
                <div
                    className="overflow-hidden rounded-md border sm:max-w-md"
                    aria-live="polite"
                >
                    {loading ? (
                        <p className="flex items-center gap-2 px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            <Spinner />
                            {t('backoffice.stock.create.searching')}
                        </p>
                    ) : found.length === 0 ? (
                        <p className="px-3 py-2 text-[0.9375rem] text-muted-foreground">
                            {t('backoffice.stock.create.nothing_found', {
                                q: term,
                            })}
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {found.map((item) => {
                                const added = chosen.includes(item.variant_id);

                                return (
                                    <li key={item.variant_id}>
                                        <button
                                            type="button"
                                            disabled={added}
                                            onClick={() => {
                                                onChoose(item);
                                                setQ('');
                                            }}
                                            className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left transition-colors hover:bg-muted/60 disabled:cursor-default disabled:opacity-60"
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
                                                {added
                                                    ? t(
                                                          'backoffice.stock.create.already_added',
                                                      )
                                                    : t(
                                                          'backoffice.stock.create.now',
                                                          { level: item.level },
                                                      )}
                                            </span>
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

AdjustStock.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        {
            title: 'backoffice.stock.create.title',
            href: adjustmentRoutes.create(),
        },
    ],
};
