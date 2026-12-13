import { Head, Link, useForm } from '@inertiajs/react';
import { X } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { Hint } from '@/components/hint';
import Heading from '@/components/heading';
import { ItemLookup } from '@/components/stock/count-item-lookup';
import type { FoundItem } from '@/components/stock/count-item-lookup';
import InputError from '@/components/input-error';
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
import { cn } from '@/lib/utils';
import { uuidv7 } from '@/lib/uuid';
import { index as stockIndex } from '@/routes/business/stock';
import counts from '@/routes/business/stock/counts';

type Kind = 'full' | 'partial' | 'cycle';

type Named = { id: string; name: string };

type Chosen = { variant_id: string; name: string; sku: string | null };

type Props = {
    /** The draft being changed; null for a new count. */
    count: {
        id: string;
        number: string;
        store_id: string;
        kind: Kind;
        category_ids: string[];
        supplier_ids: string[];
        variant_ids: string[];
        size: number | null;
        blind: boolean;
        recount_over_quantity: string | null;
        recount_over_value: string | null;
        note: string | null;
    } | null;
    chosen: Chosen[];
    shops: { id: string; name: string; code: string }[];
    categories: Named[];
    suppliers: Named[];
    baseCurrency: string;
    cycleSize: number;
    maxCycle: number;
    canSeeCosts: boolean;
};

const KINDS: Kind[] = ['full', 'partial', 'cycle'];

/**
 * CNT-01, CNT-04, CNT-07, ADR 0029: set up a stock count, or change a draft.
 * The shop, what to count (every item, chosen categories, suppliers or
 * items, or a cycle of the items longest without a count), blind or not,
 * and when a difference asks for a recount. Nothing is counted until the
 * count starts. The form makes its own id, so saving twice saves once.
 */
export default function CountForm({
    count,
    chosen: initialChosen,
    shops,
    categories,
    suppliers,
    baseCurrency,
    cycleSize,
    maxCycle,
    canSeeCosts,
}: Props) {
    const { t } = useTrans();
    const [chosen, setChosen] = useState<Chosen[]>(initialChosen);
    const form = useForm({
        id: count?.id ?? uuidv7(),
        store_id: count?.store_id ?? (shops.length === 1 ? shops[0].id : null),
        kind: count?.kind ?? ('full' as Kind),
        category_ids: count?.category_ids ?? ([] as string[]),
        supplier_ids: count?.supplier_ids ?? ([] as string[]),
        variant_ids: count?.variant_ids ?? ([] as string[]),
        size: String(count?.size ?? cycleSize),
        blind: count?.blind ?? false,
        recount_over_quantity: count?.recount_over_quantity ?? '',
        recount_over_value: count?.recount_over_value ?? '',
        note: count?.note ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const title =
        count === null
            ? t('backoffice.counts.create.title')
            : t('backoffice.counts.create.edit_title', {
                  number: count.number,
              });

    const toggle = (
        key: 'category_ids' | 'supplier_ids',
        id: string,
        on: boolean,
    ): void =>
        form.setData(
            key,
            on
                ? [...form.data[key], id]
                : form.data[key].filter((other) => other !== id),
        );

    const choose = (item: FoundItem): void => {
        if (form.data.variant_ids.includes(item.variant_id)) {
            return;
        }

        setChosen((all) => [
            ...all,
            { variant_id: item.variant_id, name: item.name, sku: item.sku },
        ]);
        form.setData('variant_ids', [
            ...form.data.variant_ids,
            item.variant_id,
        ]);
    };

    const unchoose = (id: string): void => {
        setChosen((all) => all.filter((item) => item.variant_id !== id));
        form.setData(
            'variant_ids',
            form.data.variant_ids.filter((other) => other !== id),
        );
    };

    const save = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            category_ids: data.kind === 'full' ? [] : data.category_ids,
            supplier_ids: data.kind === 'partial' ? data.supplier_ids : [],
            variant_ids: data.kind === 'partial' ? data.variant_ids : [],
            size: data.kind === 'cycle' ? Number(data.size) || null : null,
            recount_over_quantity: data.recount_over_quantity || null,
            recount_over_value: canSeeCosts
                ? data.recount_over_value || null
                : (count?.recount_over_value ?? null),
            note: data.note || null,
        }));

        if (count === null) {
            form.post(counts.store.url());
        } else {
            form.put(counts.update.url(count.id));
        }
    };

    const checkboxList = (
        key: 'category_ids' | 'supplier_ids',
        list: Named[],
        label: string,
    ) =>
        list.length > 0 && (
            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">{label}</legend>
                <div className="grid max-h-56 gap-2 overflow-y-auto rounded-md border p-3 sm:grid-cols-2">
                    {list.map((entry) => (
                        <label
                            key={entry.id}
                            className="flex items-center gap-2 text-[0.9375rem]"
                        >
                            <Checkbox
                                checked={form.data[key].includes(entry.id)}
                                onCheckedChange={(on) =>
                                    toggle(key, entry.id, on === true)
                                }
                            />
                            {entry.name}
                        </label>
                    ))}
                </div>
                <InputError message={errors[key]} />
            </fieldset>
        );

    return (
        <>
            <Head title={title} />

            <form onSubmit={save} className="max-w-3xl space-y-6">
                <Heading
                    title={title}
                    description={t('backoffice.counts.create.description')}
                    hint={t('backoffice.counts.hint')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.counts.create.what')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6">
                        <div className="grid gap-2 sm:max-w-sm">
                            <Label htmlFor="count-shop">
                                {t('backoffice.counts.create.shop')}
                            </Label>
                            <Select
                                value={form.data.store_id ?? undefined}
                                onValueChange={(value) =>
                                    form.setData('store_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="count-shop"
                                    className="w-full"
                                    aria-invalid={errors.store_id !== undefined}
                                    data-test="count-shop"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'backoffice.counts.create.choose_shop',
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

                        <div
                            role="radiogroup"
                            aria-label={t('backoffice.counts.create.what')}
                            className="grid gap-3 md:grid-cols-3"
                        >
                            {KINDS.map((kind) => (
                                <button
                                    key={kind}
                                    type="button"
                                    role="radio"
                                    aria-checked={form.data.kind === kind}
                                    onClick={() => form.setData('kind', kind)}
                                    className={cn(
                                        'rounded-md border p-4 text-left transition-colors hover:bg-muted/60',
                                        form.data.kind === kind &&
                                            'border-primary bg-primary/8 ring-1 ring-primary',
                                    )}
                                    data-test={`count-kind-${kind}`}
                                >
                                    <span className="block font-medium">
                                        {t(`backoffice.counts.kinds.${kind}`)}
                                    </span>
                                    <span className="mt-1 block text-[0.8125rem] text-muted-foreground">
                                        {t(
                                            `backoffice.counts.kind_hints.${kind}`,
                                        )}
                                    </span>
                                </button>
                            ))}
                        </div>

                        {form.data.kind === 'partial' && (
                            <div className="grid gap-6">
                                {checkboxList(
                                    'category_ids',
                                    categories,
                                    t('backoffice.counts.create.categories'),
                                )}
                                {checkboxList(
                                    'supplier_ids',
                                    suppliers,
                                    t('backoffice.counts.create.suppliers'),
                                )}
                                <div className="grid gap-2">
                                    <p className="text-sm font-medium">
                                        {t('backoffice.counts.create.items')}
                                    </p>
                                    <ItemLookup
                                        placeholder={t(
                                            'backoffice.counts.create.find',
                                        )}
                                        onChoose={choose}
                                    />
                                    {chosen.length > 0 && (
                                        <ul className="flex flex-wrap gap-2">
                                            {chosen.map((item) => (
                                                <li
                                                    key={item.variant_id}
                                                    className="flex items-center gap-1 rounded-md border bg-muted/40 py-1 pr-1 pl-3 text-[0.875rem]"
                                                >
                                                    {item.name}
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-7"
                                                        aria-label={t(
                                                            'backoffice.counts.create.remove',
                                                            { name: item.name },
                                                        )}
                                                        onClick={() =>
                                                            unchoose(
                                                                item.variant_id,
                                                            )
                                                        }
                                                    >
                                                        <X />
                                                    </Button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    <InputError message={errors.variant_ids} />
                                </div>
                                <InputError message={errors.scope} />
                            </div>
                        )}

                        {form.data.kind === 'cycle' && (
                            <div className="grid gap-6">
                                <div className="grid gap-2 sm:max-w-40">
                                    <Label htmlFor="count-size">
                                        {t('backoffice.counts.create.size')}
                                    </Label>
                                    <Input
                                        id="count-size"
                                        type="number"
                                        inputMode="numeric"
                                        min={1}
                                        max={maxCycle}
                                        value={form.data.size}
                                        onChange={(e) =>
                                            form.setData('size', e.target.value)
                                        }
                                        aria-invalid={errors.size !== undefined}
                                    />
                                    <InputError message={errors.size} />
                                </div>
                                {checkboxList(
                                    'category_ids',
                                    categories,
                                    t(
                                        'backoffice.counts.create.cycle_category',
                                    ),
                                )}
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.counts.create.options')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-6">
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="count-blind"
                                checked={form.data.blind}
                                onCheckedChange={(on) =>
                                    form.setData('blind', on === true)
                                }
                                className="mt-0.5"
                                data-test="count-blind"
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="count-blind">
                                    {t('backoffice.counts.create.blind')}
                                </Label>
                                <Hint>
                                    {t('backoffice.counts.create.blind_hint')}
                                </Hint>
                            </div>
                        </div>

                        <fieldset className="grid gap-3">
                            <legend className="text-sm font-medium">
                                {t('backoffice.counts.create.recount')}
                            </legend>
                            <Hint>
                                {t('backoffice.counts.create.recount_hint')}
                            </Hint>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="count-over-quantity">
                                        {t(
                                            'backoffice.counts.create.recount_quantity',
                                        )}
                                    </Label>
                                    <Input
                                        id="count-over-quantity"
                                        inputMode="decimal"
                                        value={form.data.recount_over_quantity}
                                        onChange={(e) =>
                                            form.setData(
                                                'recount_over_quantity',
                                                e.target.value,
                                            )
                                        }
                                        aria-invalid={
                                            errors.recount_over_quantity !==
                                            undefined
                                        }
                                    />
                                    <InputError
                                        message={errors.recount_over_quantity}
                                    />
                                </div>
                                {canSeeCosts && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="count-over-value">
                                            {t(
                                                'backoffice.counts.create.recount_value',
                                                { currency: baseCurrency },
                                            )}
                                        </Label>
                                        <Input
                                            id="count-over-value"
                                            inputMode="decimal"
                                            value={form.data.recount_over_value}
                                            onChange={(e) =>
                                                form.setData(
                                                    'recount_over_value',
                                                    e.target.value,
                                                )
                                            }
                                            aria-invalid={
                                                errors.recount_over_value !==
                                                undefined
                                            }
                                        />
                                        <InputError
                                            message={errors.recount_over_value}
                                        />
                                    </div>
                                )}
                            </div>
                        </fieldset>

                        <div className="grid gap-2">
                            <Label htmlFor="count-note">
                                {t('backoffice.counts.create.note')}
                            </Label>
                            <textarea
                                id="count-note"
                                rows={2}
                                maxLength={500}
                                placeholder={t(
                                    'backoffice.counts.create.note_placeholder',
                                )}
                                value={form.data.note}
                                onChange={(e) =>
                                    form.setData('note', e.target.value)
                                }
                                aria-invalid={errors.note !== undefined}
                                className="min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-[0.9375rem] shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive"
                            />
                            <InputError message={errors.note} />
                        </div>
                    </CardContent>
                </Card>

                <div className="flex flex-wrap gap-3">
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-test="save-count"
                    >
                        {form.processing && <Spinner />}
                        {count === null
                            ? t('backoffice.counts.create.save')
                            : t('backoffice.counts.create.save_changes')}
                    </Button>
                    <Button variant="outline" asChild>
                        <Link
                            href={
                                count === null
                                    ? counts.index()
                                    : counts.show(count.id)
                            }
                        >
                            {t('backoffice.counts.create.cancel')}
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

CountForm.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.counts.title', href: counts.index() },
    ],
};
