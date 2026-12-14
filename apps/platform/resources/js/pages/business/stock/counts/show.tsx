import { Head, Link, router, usePoll } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowUpRight,
    ClipboardCheck,
    Info,
    PenSquare,
    Play,
    RotateCcw,
    Scale,
    Search,
    TriangleAlert,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useMemo, useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import {
    DataTable,
    EmptyRow,
    SummaryFigures,
    TableBody,
    TableHead,
    TableRow,
    Td,
    Th,
} from '@/components/data-table';
import type { Figure } from '@/components/data-table';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { ItemLookup } from '@/components/stock/count-item-lookup';
import { STATUS_BADGE } from '@/components/stock/count-status';
import type { CountStatus } from '@/components/stock/count-status';
import type { FoundItem } from '@/components/stock/count-item-lookup';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { cn } from '@/lib/utils';
import { uuidv7 } from '@/lib/uuid';
import {
    index as stockIndex,
    show as stockItem,
} from '@/routes/business/stock';
import counts from '@/routes/business/stock/counts';

type Item = {
    variant_id: string;
    name: string | null;
    sku: string | null;
    unit: string | null;
    fractions: boolean;
    round: number;
    added: boolean;
    recount: boolean;
    /** Everyone's count in the item's round; null when not counted. */
    counted: string | null;
    /** The person looking's own count in the round. */
    mine: string | null;
    counted_at: string | null;
    /** Hidden (null) on a blind count, or from people who may not see it. */
    expected: string | null;
    variance: string | null;
    value: string | null;
    over: boolean;
};

type Props = {
    count: {
        id: string;
        number: string;
        status: CountStatus;
        kind: 'full' | 'partial' | 'cycle';
        blind: boolean;
        shop: string | null;
        note: string | null;
        scope: {
            categories: string[];
            suppliers: string[];
            items: number;
            size: number | null;
        };
        recount_over_quantity: string | null;
        recount_over_value: string | null;
        created_at: string;
        created_by: string | null;
        started_at: string | null;
        started_by: string | null;
        posted_at: string | null;
        posted_by: string | null;
        cancelled_at: string | null;
        cancelled_by: string | null;
    };
    items: Item[];
    progress: { counted: number; total: number };
    totals: {
        gains: string;
        losses: string;
        net: string;
        uncosted: number;
        currency: string;
    } | null;
    unsynced: string[];
    /** ADR 0029 part 4b: till entries stored with a flag, by reason. */
    notCounted: { reason: string; entries: number }[];
    showVariance: boolean;
    canCount: boolean;
    canReview: boolean;
    canSeeCosts: boolean;
    baseCurrency: string;
};

type Filter = 'all' | 'not_counted' | 'counted' | 'differences' | 'over';

const FILTERS: Filter[] = [
    'all',
    'not_counted',
    'counted',
    'differences',
    'over',
];

/** What the page refreshes while people count. */
const LIVE = ['items', 'progress', 'totals', 'unsynced', 'notCounted', 'count'];

/**
 * Quantities as thousandths, so a person's count can be changed by the
 * exact difference without floating point.
 */
function toMilli(quantity: string): number | null {
    const match = /^(-?)(\d{1,9})(?:\.(\d{1,3}))?$/.exec(quantity.trim());

    if (match === null) {
        return null;
    }

    const milli =
        Number(match[2]) * 1000 + Number((match[3] ?? '').padEnd(3, '0'));

    return match[1] === '-' ? -milli : milli;
}

function fromMilli(milli: number): string {
    const sign = milli < 0 ? '-' : '';
    const abs = Math.abs(milli);
    const fraction = String(abs % 1000)
        .padStart(3, '0')
        .replace(/0+$/, '');

    return `${sign}${Math.floor(abs / 1000)}${fraction === '' ? '' : `.${fraction}`}`;
}

/**
 * CNT-01 to CNT-08, ADR 0029: one stock count. A draft starts here; while
 * counting, people scan or find items and type how many, and everyone's
 * counts add up (refreshed every few seconds); in review, a manager sees
 * each difference against what was expected when the item was counted,
 * asks for recounts and posts. Posted counts show their stored results.
 */
export default function StockCountPage({
    count,
    items,
    progress,
    totals,
    unsynced,
    notCounted,
    showVariance,
    canCount,
    canReview,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const counting = count.status === 'counting';
    const review = count.status === 'review';
    const [filter, setFilter] = useState<Filter>('all');
    const [find, setFind] = useState('');
    const [selected, setSelected] = useState<string[]>([]);
    const [editing, setEditing] = useState<Item | null>(null);
    const [picked, setPicked] = useState<FoundItem | null>(null);
    const [quantity, setQuantity] = useState('');
    const [entryError, setEntryError] = useState<string | undefined>();
    const [sending, setSending] = useState(false);
    const [last, setLast] = useState<string | null>(null);
    const showExpected = items.some((item) => item.expected !== null);

    usePoll(10000, { only: LIVE }, { autoStart: counting || review });

    const shown = useMemo(() => {
        const text = find.trim().toLowerCase();

        return items.filter((item) => {
            if (
                text !== '' &&
                !(item.name ?? '').toLowerCase().includes(text) &&
                !(item.sku ?? '').toLowerCase().startsWith(text)
            ) {
                return false;
            }

            return match(filter, {
                all: true,
                not_counted: item.counted === null,
                counted: item.counted !== null,
                differences:
                    item.variance !== null && toMilli(item.variance) !== 0,
                over: item.over,
            });
        });
    }, [items, filter, find]);

    const record = (
        variantId: string,
        amount: string,
        label: string,
        done?: () => void,
    ): void => {
        setSending(true);
        setEntryError(undefined);
        router.post(
            counts.entries.url(count.id),
            { id: uuidv7(), variant_id: variantId, quantity: amount },
            {
                preserveScroll: true,
                preserveState: true,
                only: LIVE,
                onSuccess: () => {
                    setLast(
                        t('backoffice.counts.show.added', {
                            name: label,
                            quantity: amount,
                        }),
                    );
                    done?.();
                },
                onError: (errors) =>
                    setEntryError(
                        errors.quantity ??
                            errors.count ??
                            errors.variant_id ??
                            errors.id,
                    ),
                onFinish: () => setSending(false),
            },
        );
    };

    const addPicked = (event: FormEvent): void => {
        event.preventDefault();

        if (picked === null || toMilli(quantity) === null) {
            setEntryError(t('backoffice.counts.errors.quantity'));

            return;
        }

        record(picked.variant_id, quantity, picked.name, () => {
            setPicked(null);
            setQuantity('');
        });
    };

    const saveMine = (event: FormEvent): void => {
        event.preventDefault();

        if (editing === null) {
            return;
        }

        const target = toMilli(quantity);

        if (target === null || target < 0) {
            setEntryError(t('backoffice.counts.errors.quantity'));

            return;
        }

        const diff = target - (toMilli(editing.mine ?? '0') ?? 0);

        if (diff === 0) {
            setEditing(null);

            return;
        }

        record(editing.variant_id, fromMilli(diff), editing.name ?? '', () => {
            setEditing(null);
            setQuantity('');
        });
    };

    const recount = (): void =>
        router.post(
            counts.recount.url(count.id),
            { variant_ids: selected },
            { preserveScroll: true, onSuccess: () => setSelected([]) },
        );

    const over = items.filter((item) => item.over).map((i) => i.variant_id);

    const figures: Figure[] =
        totals === null
            ? []
            : [
                  {
                      key: 'gains',
                      label: t('backoffice.counts.show.totals.gains', {
                          currency: totals.currency,
                      }),
                      value: totals.gains,
                      icon: ArrowUpRight,
                      tone: 'bg-success/16 text-success',
                  },
                  {
                      key: 'losses',
                      label: t('backoffice.counts.show.totals.losses', {
                          currency: totals.currency,
                      }),
                      value: totals.losses,
                      icon: ArrowDownRight,
                      tone: 'bg-destructive/16 text-destructive',
                  },
                  {
                      key: 'net',
                      label: totals.net.startsWith('-')
                          ? t('backoffice.counts.show.totals.net', {
                                currency: totals.currency,
                            })
                          : t('backoffice.counts.show.totals.net_gain', {
                                currency: totals.currency,
                            }),
                      value: totals.net,
                      icon: Scale,
                      tone: 'bg-primary/16 text-primary',
                      hint: t('backoffice.counts.show.totals.net_hint'),
                  },
              ];

    const scope =
        count.kind === 'full'
            ? [t('backoffice.counts.show.scope_full')]
            : [
                  count.scope.size !== null &&
                      t('backoffice.counts.show.scope_cycle', {
                          size: count.scope.size,
                      }),
                  count.scope.categories.length > 0 &&
                      t('backoffice.counts.show.scope_categories', {
                          names: count.scope.categories.join(', '),
                      }),
                  count.scope.suppliers.length > 0 &&
                      t('backoffice.counts.show.scope_suppliers', {
                          names: count.scope.suppliers.join(', '),
                      }),
                  count.scope.items > 0 &&
                      t('backoffice.counts.show.scope_items', {
                          count: count.scope.items,
                      }),
              ].filter((line): line is string => typeof line === 'string');

    const threshold =
        count.recount_over_quantity !== null &&
        count.recount_over_value !== null
            ? t('backoffice.counts.show.thresholds', {
                  quantity: count.recount_over_quantity,
                  value: `${baseCurrency} ${count.recount_over_value}`,
              })
            : count.recount_over_quantity !== null
              ? t('backoffice.counts.show.threshold_quantity', {
                    quantity: count.recount_over_quantity,
                })
              : count.recount_over_value !== null
                ? t('backoffice.counts.show.threshold_value', {
                      value: `${baseCurrency} ${count.recount_over_value}`,
                  })
                : null;

    const columns =
        2 +
        (review && canReview ? 1 : 0) +
        (counting ? 1 : 0) +
        (showExpected ? 1 : 0) +
        (showVariance ? 1 : 0) +
        (showVariance && canSeeCosts ? 1 : 0);

    return (
        <>
            <Head title={count.number} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={count.number}
                        description={[
                            count.shop,
                            t(`backoffice.counts.kinds.${count.kind}`),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    />
                    <div className="flex flex-wrap items-center gap-2">
                        {count.blind && (
                            <Badge variant="secondary">
                                {t('backoffice.counts.blind')}
                            </Badge>
                        )}
                        <Badge
                            variant={STATUS_BADGE[count.status]}
                            data-test="count-status"
                        >
                            {t(`backoffice.counts.statuses.${count.status}`)}
                        </Badge>
                    </div>
                </div>

                <Card>
                    <CardContent className="grid gap-2 text-[0.9375rem]">
                        {scope.map((line) => (
                            <p key={line}>{line}</p>
                        ))}
                        {threshold !== null && (
                            <p className="text-muted-foreground">{threshold}</p>
                        )}
                        {count.note && (
                            <p className="text-muted-foreground">
                                {count.note}
                            </p>
                        )}
                        <p className="text-[0.8125rem] text-muted-foreground">
                            {[
                                t('backoffice.counts.show.made', {
                                    person: count.created_by ?? '—',
                                    when: formatMoment(count.created_at),
                                }),
                                count.started_at &&
                                    t('backoffice.counts.show.started', {
                                        person: count.started_by ?? '—',
                                        when: formatMoment(count.started_at),
                                    }),
                                count.posted_at &&
                                    t('backoffice.counts.show.posted', {
                                        person: count.posted_by ?? '—',
                                        when: formatMoment(count.posted_at),
                                    }),
                                count.cancelled_at &&
                                    t('backoffice.counts.show.cancelled', {
                                        person: count.cancelled_by ?? '—',
                                        when: formatMoment(count.cancelled_at),
                                    }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </CardContent>
                </Card>

                {count.status === 'draft' && (
                    <Card>
                        <CardContent className="grid gap-4">
                            <Hint>
                                {t('backoffice.counts.show.draft_hint')}
                            </Hint>
                            {canCount && (
                                <div className="flex flex-wrap gap-3">
                                    <ConfirmAction
                                        url={counts.start.url(count.id)}
                                        tone="default"
                                        trigger={
                                            <Button data-test="start-count">
                                                <Play />
                                                {t(
                                                    'backoffice.counts.show.start',
                                                )}
                                            </Button>
                                        }
                                        title={t(
                                            'backoffice.counts.show.start',
                                        )}
                                        description={t(
                                            'backoffice.counts.show.draft_hint',
                                        )}
                                        confirmLabel={t(
                                            'backoffice.counts.show.start',
                                        )}
                                        errorKey="count"
                                        test="confirm-start"
                                    />
                                    <Button variant="outline" asChild>
                                        <Link href={counts.edit(count.id)}>
                                            <PenSquare />
                                            {t('backoffice.counts.show.edit')}
                                        </Link>
                                    </Button>
                                    <CancelCount
                                        number={count.number}
                                        id={count.id}
                                    />
                                </div>
                            )}
                        </CardContent>
                    </Card>
                )}

                {counting && canCount && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.counts.show.scan')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            <Hint>{t('backoffice.counts.show.scan_hint')}</Hint>
                            {count.blind && (
                                <Hint>
                                    {t('backoffice.counts.show.blind_counting')}
                                </Hint>
                            )}
                            <ItemLookup
                                placeholder={t('backoffice.counts.show.scan')}
                                autoFocus
                                onChoose={(item) => {
                                    setPicked(item);
                                    setQuantity('');
                                    setEntryError(undefined);
                                }}
                                onScan={(item) =>
                                    record(item.variant_id, '1', item.name)
                                }
                            />
                            {picked !== null && (
                                <form
                                    onSubmit={addPicked}
                                    className="flex flex-wrap items-end gap-3"
                                >
                                    <div className="grid gap-2">
                                        <Label htmlFor="count-quantity">
                                            {picked.name} ·{' '}
                                            {t(
                                                'backoffice.counts.show.quantity',
                                            )}
                                        </Label>
                                        <Input
                                            id="count-quantity"
                                            inputMode={
                                                picked.fractions
                                                    ? 'decimal'
                                                    : 'numeric'
                                            }
                                            className="w-36"
                                            autoFocus
                                            value={quantity}
                                            onChange={(e) =>
                                                setQuantity(e.target.value)
                                            }
                                            data-test="count-quantity"
                                        />
                                    </div>
                                    <Button
                                        type="submit"
                                        disabled={sending}
                                        data-test="count-add"
                                    >
                                        {sending && <Spinner />}
                                        {t('backoffice.counts.show.add')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setPicked(null)}
                                    >
                                        {t('backoffice.counts.create.cancel')}
                                    </Button>
                                </form>
                            )}
                            {editing === null && (
                                <InputError message={entryError} />
                            )}
                            {last !== null && (
                                <p
                                    className="text-[0.875rem] text-success"
                                    aria-live="polite"
                                >
                                    {last}
                                </p>
                            )}
                            <div className="flex flex-wrap items-center gap-3 border-t pt-4">
                                <ConfirmAction
                                    url={counts.finish.url(count.id)}
                                    tone="default"
                                    trigger={
                                        <Button data-test="finish-count">
                                            <ClipboardCheck />
                                            {t('backoffice.counts.show.finish')}
                                        </Button>
                                    }
                                    title={t('backoffice.counts.show.finish')}
                                    description={t(
                                        'backoffice.counts.show.finish_hint',
                                    )}
                                    confirmLabel={t(
                                        'backoffice.counts.show.finish',
                                    )}
                                    errorKey="count"
                                    test="confirm-finish"
                                />
                                {canReview && (
                                    <CancelCount
                                        number={count.number}
                                        id={count.id}
                                    />
                                )}
                                <span className="text-[0.8125rem] text-muted-foreground">
                                    {t('backoffice.counts.show.refreshing')}
                                </span>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {unsynced.length > 0 && (counting || review) && (
                    <Alert
                        className="border-warning/40 [&>svg]:text-warning"
                        data-test="count-unsynced"
                    >
                        <TriangleAlert />
                        <AlertDescription>
                            {t('backoffice.counts.show.unsynced', {
                                tills: unsynced.join(', '),
                            })}
                        </AlertDescription>
                    </Alert>
                )}

                {notCounted.length > 0 && (
                    <Alert data-test="count-not-counted">
                        <Info />
                        <AlertDescription>
                            <p>{t('backoffice.counts.show.not_counted')}</p>
                            <ul className="list-disc ps-5">
                                {notCounted.map((row) => (
                                    <li key={row.reason}>
                                        {t(
                                            `backoffice.counts.show.not_counted_reasons.${row.reason}`,
                                            { count: row.entries },
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </AlertDescription>
                    </Alert>
                )}

                {figures.length > 0 && (
                    <div className="space-y-2">
                        <SummaryFigures figures={figures} />
                        {totals !== null && totals.uncosted > 0 && (
                            <Hint>
                                {t('backoffice.counts.show.totals.uncosted', {
                                    count: totals.uncosted,
                                })}
                            </Hint>
                        )}
                    </div>
                )}

                {review && canReview && (
                    <div className="flex flex-wrap items-center gap-3">
                        <ConfirmAction
                            url={counts.post.url(count.id)}
                            tone="default"
                            trigger={
                                <Button data-test="post-count">
                                    <ClipboardCheck />
                                    {t('backoffice.counts.show.post')}
                                </Button>
                            }
                            title={t('backoffice.counts.show.post_title', {
                                number: count.number,
                            })}
                            description={t(
                                'backoffice.counts.show.post_description',
                            )}
                            confirmLabel={t(
                                'backoffice.counts.show.post_confirm',
                            )}
                            errorKey="count"
                            test="confirm-post"
                        />
                        <Button
                            variant="outline"
                            disabled={selected.length === 0}
                            onClick={recount}
                            data-test="recount"
                        >
                            <RotateCcw />
                            {t('backoffice.counts.show.recount_selected', {
                                count: Math.max(selected.length, 1),
                            })}
                        </Button>
                        {over.length > 0 && (
                            <Button
                                variant="ghost"
                                onClick={() => setSelected(over)}
                            >
                                {t('backoffice.counts.show.recount_over')}
                            </Button>
                        )}
                        <ConfirmAction
                            url={counts.reopen.url(count.id)}
                            tone="default"
                            trigger={
                                <Button variant="outline">
                                    {t('backoffice.counts.show.reopen')}
                                </Button>
                            }
                            title={t('backoffice.counts.show.reopen')}
                            description={t('backoffice.counts.show.scan_hint')}
                            confirmLabel={t('backoffice.counts.show.reopen')}
                            errorKey="count"
                        />
                        <CancelCount number={count.number} id={count.id} />
                    </div>
                )}

                {count.status !== 'draft' && (
                    <Card className="gap-0 py-0">
                        <div className="flex flex-wrap items-center gap-3 px-6 py-4">
                            <Input
                                icon={Search}
                                type="search"
                                className="sm:max-w-xs"
                                placeholder={t(
                                    'backoffice.counts.show.find_in_list',
                                )}
                                aria-label={t(
                                    'backoffice.counts.show.find_in_list',
                                )}
                                value={find}
                                onChange={(e) => setFind(e.target.value)}
                            />
                            <div
                                className="flex flex-wrap gap-2"
                                role="group"
                                aria-label={t('backoffice.counts.show.filter')}
                            >
                                {FILTERS.filter(
                                    (option) =>
                                        showVariance ||
                                        (option !== 'differences' &&
                                            option !== 'over'),
                                ).map((option) => (
                                    <Button
                                        key={option}
                                        size="sm"
                                        variant={
                                            filter === option
                                                ? 'default'
                                                : 'outline'
                                        }
                                        aria-pressed={filter === option}
                                        onClick={() => setFilter(option)}
                                    >
                                        {t(
                                            `backoffice.counts.show.filters.${option}`,
                                        )}
                                    </Button>
                                ))}
                            </div>
                            {count.status !== 'posted' &&
                                count.status !== 'cancelled' && (
                                    <span className="text-[0.875rem] text-muted-foreground tabular-nums sm:ml-auto">
                                        {t('backoffice.counts.progress', {
                                            counted: progress.counted,
                                            total: progress.total,
                                        })}
                                    </span>
                                )}
                        </div>
                        <DataTable>
                            <TableHead>
                                {review && canReview && (
                                    <Th first className="w-10">
                                        <span className="sr-only">
                                            {t(
                                                'backoffice.counts.show.recount',
                                            )}
                                        </span>
                                    </Th>
                                )}
                                <Th first={!(review && canReview)}>
                                    {t('backoffice.counts.show.columns.item')}
                                </Th>
                                {counting && (
                                    <Th className="text-right">
                                        {t(
                                            'backoffice.counts.show.columns.mine',
                                        )}
                                    </Th>
                                )}
                                <Th className="text-right" last={columns === 2}>
                                    {t(
                                        'backoffice.counts.show.columns.counted',
                                    )}
                                </Th>
                                {showExpected && (
                                    <Th
                                        className="text-right"
                                        last={!showVariance}
                                    >
                                        {t(
                                            'backoffice.counts.show.columns.expected',
                                        )}
                                    </Th>
                                )}
                                {showVariance && (
                                    <Th
                                        className="text-right"
                                        last={!canSeeCosts}
                                    >
                                        {t(
                                            'backoffice.counts.show.columns.difference',
                                        )}
                                    </Th>
                                )}
                                {showVariance && canSeeCosts && (
                                    <Th last className="text-right">
                                        {t(
                                            'backoffice.counts.show.columns.value',
                                            { currency: baseCurrency },
                                        )}
                                    </Th>
                                )}
                            </TableHead>
                            <TableBody>
                                {shown.length === 0 && (
                                    <EmptyRow columns={columns}>
                                        <p className="py-6 text-center text-muted-foreground">
                                            {items.length === 0
                                                ? t(
                                                      'backoffice.counts.show.no_items',
                                                  )
                                                : t(
                                                      'backoffice.counts.show.nothing_matches',
                                                  )}
                                        </p>
                                    </EmptyRow>
                                )}
                                {shown.map((item) => (
                                    <TableRow
                                        key={item.variant_id}
                                        data-test="count-item"
                                        className={cn(
                                            item.over && 'bg-warning/8',
                                        )}
                                    >
                                        {review && canReview && (
                                            <Td first>
                                                <Checkbox
                                                    aria-label={t(
                                                        'backoffice.counts.show.recount',
                                                    )}
                                                    checked={selected.includes(
                                                        item.variant_id,
                                                    )}
                                                    onCheckedChange={(on) =>
                                                        setSelected((all) =>
                                                            on === true
                                                                ? [
                                                                      ...all,
                                                                      item.variant_id,
                                                                  ]
                                                                : all.filter(
                                                                      (id) =>
                                                                          id !==
                                                                          item.variant_id,
                                                                  ),
                                                        )
                                                    }
                                                />
                                            </Td>
                                        )}
                                        <Td first={!(review && canReview)}>
                                            <Link
                                                href={stockItem(
                                                    item.variant_id,
                                                )}
                                                className="font-medium text-foreground hover:text-primary"
                                            >
                                                {item.name ??
                                                    t(
                                                        'backoffice.counts.show.removed_item',
                                                    )}
                                            </Link>
                                            <div className="flex flex-wrap items-center gap-1.5 font-mono text-[0.8125rem] text-muted-foreground">
                                                {item.sku}
                                                {item.recount && (
                                                    <Badge variant="info">
                                                        {t(
                                                            'backoffice.counts.show.round',
                                                            {
                                                                round: item.round,
                                                            },
                                                        )}
                                                    </Badge>
                                                )}
                                                {item.added && (
                                                    <Badge variant="secondary">
                                                        {t(
                                                            'backoffice.counts.show.added_item',
                                                        )}
                                                    </Badge>
                                                )}
                                                {item.over && (
                                                    <Badge variant="warning">
                                                        {t(
                                                            'backoffice.counts.show.over',
                                                        )}
                                                    </Badge>
                                                )}
                                            </div>
                                        </Td>
                                        {counting && (
                                            <Td className="text-right whitespace-nowrap tabular-nums">
                                                {item.mine ?? '—'}
                                                {canCount && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="ml-1 size-7"
                                                        aria-label={t(
                                                            'backoffice.counts.show.change_mine',
                                                            {
                                                                name:
                                                                    item.name ??
                                                                    '',
                                                            },
                                                        )}
                                                        onClick={() => {
                                                            setEditing(item);
                                                            setQuantity(
                                                                item.mine ?? '',
                                                            );
                                                            setEntryError(
                                                                undefined,
                                                            );
                                                        }}
                                                    >
                                                        <PenSquare />
                                                    </Button>
                                                )}
                                            </Td>
                                        )}
                                        <Td
                                            className="text-right whitespace-nowrap tabular-nums"
                                            last={columns === 2}
                                        >
                                            {item.counted ?? (
                                                <span className="text-muted-foreground">
                                                    {count.status === 'posted'
                                                        ? t(
                                                              'backoffice.counts.show.left_as_is',
                                                          )
                                                        : t(
                                                              'backoffice.counts.show.not_counted',
                                                          )}
                                                </span>
                                            )}
                                        </Td>
                                        {showExpected && (
                                            <Td
                                                className="text-right whitespace-nowrap text-muted-foreground tabular-nums"
                                                last={!showVariance}
                                            >
                                                {item.expected ?? '—'}
                                            </Td>
                                        )}
                                        {showVariance && (
                                            <Td
                                                className={cn(
                                                    'text-right whitespace-nowrap tabular-nums',
                                                    item.variance?.startsWith(
                                                        '-',
                                                    ) && 'text-destructive',
                                                )}
                                                last={!canSeeCosts}
                                            >
                                                {item.variance ?? '—'}
                                            </Td>
                                        )}
                                        {showVariance && canSeeCosts && (
                                            <Td
                                                last
                                                className="text-right whitespace-nowrap tabular-nums"
                                            >
                                                {item.value ?? '—'}
                                            </Td>
                                        )}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </DataTable>
                    </Card>
                )}

                <Button variant="ghost" asChild>
                    <Link href={counts.index()}>
                        {t('backoffice.counts.show.back')}
                    </Link>
                </Button>
            </div>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEditing(null);
                        setEntryError(undefined);
                    }
                }}
            >
                <DialogContent>
                    <form onSubmit={saveMine} className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>
                                {t('backoffice.counts.show.change_mine', {
                                    name: editing?.name ?? '',
                                })}
                            </DialogTitle>
                            <DialogDescription>
                                {t('backoffice.counts.show.change_mine_hint')}
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-2">
                            <Label htmlFor="count-mine">
                                {t('backoffice.counts.show.columns.mine')}
                            </Label>
                            <Input
                                id="count-mine"
                                inputMode={
                                    editing?.fractions ? 'decimal' : 'numeric'
                                }
                                autoFocus
                                value={quantity}
                                onChange={(e) => setQuantity(e.target.value)}
                            />
                            <InputError message={entryError} />
                        </div>
                        <DialogFooter>
                            <Button type="submit" disabled={sending}>
                                {sending && <Spinner />}
                                {t('backoffice.counts.show.save_mine')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

function CancelCount({ id, number }: { id: string; number: string }) {
    const { t } = useTrans();

    return (
        <ConfirmAction
            url={counts.cancel.url(id)}
            trigger={
                <Button variant="ghost" className="text-destructive">
                    {t('backoffice.counts.show.cancel')}
                </Button>
            }
            title={t('backoffice.counts.show.cancel_title', { number })}
            description={t('backoffice.counts.show.cancel_description')}
            confirmLabel={t('backoffice.counts.show.cancel_confirm')}
            errorKey="count"
            test="cancel-count"
        />
    );
}

function match(filter: Filter, cases: Record<Filter, boolean>): boolean {
    return cases[filter];
}

StockCountPage.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.counts.title', href: counts.index() },
    ],
};
