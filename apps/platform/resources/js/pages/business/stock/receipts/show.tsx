import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ArrowLeft, Info, Undo2 } from 'lucide-react';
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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { uuidv7 } from '@/lib/uuid';
import stockRoutes, { index as stockIndex } from '@/routes/business/stock';
import orders from '@/routes/business/stock/orders';
import receipts from '@/routes/business/stock/receipts';

type Line = {
    id: string;
    variant_id: string;
    /** Null when the item is no longer in the products. */
    name: string | null;
    sku: string | null;
    unit: string | null;
    /** The pack bought, or null for single units. */
    pack: string | null;
    quantity: string;
    /** Stock added (or taken out, on a reversal), in the item's unit. */
    units: string;
    unit_cost: string | null;
    total: string | null;
    cost_before: string | null;
    cost_after: string | null;
    supplier_code: string | null;
    reversed: boolean;
};

type Props = {
    receipt: {
        id: string;
        number: string;
        at: string;
        shop: string | null;
        supplier: string | null;
        supplier_invoice: string | null;
        invoice_date: string | null;
        currency: string;
        /** Units of the currency per 1 base unit; null for the base. */
        rate: string | null;
        note: string | null;
        by: string | null;
        reverses: { id: string; number: string } | null;
        /** SUP-09: the order it was received against. */
        order: { id: string; number: string; date: string } | null;
        reversed_by: string[];
        lines: Line[];
        total: string | null;
        total_in_base: string | null;
    };
    canReverse: boolean;
    canSeeCosts: boolean;
    baseCurrency: string;
};

/**
 * SUP-03, SUP-04, INV-07, ADR 0028: one delivery: where it went, from whom, each
 * line with what it cost and how it moved the item's average cost. Never
 * edited; lines received by mistake are reversed with a new receipt.
 */
export default function GoodsReceipt({
    receipt,
    canReverse,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const shop = receipt.shop ?? '';
    const details: { label: string; value: string; test: string }[] = [];

    if (receipt.supplier_invoice) {
        details.push({
            label: t('backoffice.receipts.show.invoice'),
            value: receipt.supplier_invoice,
            test: 'receipt-invoice',
        });
    }

    if (receipt.invoice_date) {
        details.push({
            label: t('backoffice.receipts.show.invoice_date'),
            value: receipt.invoice_date,
            test: 'receipt-invoice-date',
        });
    }

    details.push({
        label: t('backoffice.receipts.show.currency'),
        value: receipt.currency,
        test: 'receipt-currency',
    });

    if (receipt.rate) {
        details.push({
            label: t('backoffice.receipts.show.rate'),
            value: t('backoffice.receipts.show.rate_value', {
                base: baseCurrency,
                rate: receipt.rate,
                currency: receipt.currency,
            }),
            test: 'receipt-rate',
        });
    }

    return (
        <>
            <Head title={receipt.number} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('backoffice.receipts.show.title', {
                            number: receipt.number,
                        })}
                        description={[
                            receipt.supplier
                                ? t(
                                      'backoffice.receipts.show.subtitle_supplier',
                                      { supplier: receipt.supplier, shop },
                                  )
                                : t('backoffice.receipts.show.subtitle', {
                                      shop,
                                  }),
                            t('backoffice.receipts.show.made', {
                                person: receipt.by ?? '—',
                                when: formatMoment(receipt.at),
                            }),
                        ].join(' · ')}
                    />
                    <div className="flex flex-wrap gap-2">
                        {canReverse && <ReverseDialog receipt={receipt} />}
                        <Button variant="secondary" asChild>
                            <Link href={receipts.index()}>
                                <ArrowLeft />
                                {t('backoffice.receipts.show.back')}
                            </Link>
                        </Button>
                    </div>
                </div>

                {receipt.reverses && (
                    <Alert data-test="receipt-reverses">
                        <Info />
                        <AlertDescription>
                            <Link
                                href={receipts.show(receipt.reverses.id)}
                                className="text-primary hover:underline"
                            >
                                {t('backoffice.receipts.show.reverses', {
                                    number: receipt.reverses.number,
                                })}
                            </Link>
                        </AlertDescription>
                    </Alert>
                )}

                {receipt.order && (
                    <Alert data-test="receipt-order">
                        <Info />
                        <AlertDescription>
                            <Link
                                href={orders.show(receipt.order.id)}
                                className="text-primary hover:underline"
                            >
                                {t('backoffice.receipts.show.order', {
                                    number: receipt.order.number,
                                    date: receipt.order.date,
                                })}
                            </Link>
                        </AlertDescription>
                    </Alert>
                )}

                {receipt.reversed_by.length > 0 && (
                    <Alert data-test="receipt-reversed-by">
                        <Info />
                        <AlertDescription>
                            {t('backoffice.receipts.show.reversed_by', {
                                numbers: receipt.reversed_by.join(', '),
                            })}
                        </AlertDescription>
                    </Alert>
                )}

                <Card className="px-6 py-4">
                    <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {details.map((detail) => (
                            <div key={detail.test} data-test={detail.test}>
                                <dt className="text-[0.8125rem] text-muted-foreground">
                                    {detail.label}
                                </dt>
                                <dd className="font-medium">{detail.value}</dd>
                            </div>
                        ))}
                    </dl>
                    {receipt.note && (
                        <div data-test="receipt-note">
                            <div className="text-[0.8125rem] text-muted-foreground">
                                {t('backoffice.receipts.show.note')}
                            </div>
                            <p className="whitespace-pre-line">
                                {receipt.note}
                            </p>
                        </div>
                    )}
                </Card>

                <Card className="gap-0 py-0">
                    <h2 className="p-6 text-lg font-medium">
                        {t('backoffice.receipts.show.lines')}
                    </h2>
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.receipts.show.columns.item')}
                            </Th>
                            <Th className="text-right">
                                {t('backoffice.receipts.show.columns.quantity')}
                            </Th>
                            <Th last={!canSeeCosts} className="text-right">
                                {t('backoffice.receipts.show.columns.units')}
                            </Th>
                            {canSeeCosts && (
                                <>
                                    <Th className="text-right">
                                        {t(
                                            'backoffice.receipts.show.columns.unit_cost',
                                            { currency: receipt.currency },
                                        )}
                                    </Th>
                                    <Th className="text-right">
                                        {t(
                                            'backoffice.receipts.show.columns.total',
                                            { currency: receipt.currency },
                                        )}
                                    </Th>
                                    <Th last className="text-right">
                                        {t(
                                            'backoffice.receipts.show.columns.cost',
                                            { currency: baseCurrency },
                                        )}
                                    </Th>
                                </>
                            )}
                        </TableHead>
                        <TableBody>
                            {receipt.lines.map((line) => (
                                <TableRow
                                    key={line.id}
                                    data-test="receipt-line"
                                >
                                    <Td first>
                                        <ItemCell line={line} />
                                    </Td>
                                    <Td className="text-right tabular-nums">
                                        {line.quantity}
                                        {line.pack && (
                                            <div className="text-[0.8125rem] text-muted-foreground">
                                                {line.pack}
                                            </div>
                                        )}
                                    </Td>
                                    <Td
                                        last={!canSeeCosts}
                                        className={
                                            line.units.startsWith('-')
                                                ? 'text-right font-medium text-destructive tabular-nums'
                                                : 'text-right font-medium text-success tabular-nums'
                                        }
                                    >
                                        {line.units.startsWith('-')
                                            ? line.units
                                            : `+${line.units}`}
                                    </Td>
                                    {canSeeCosts && (
                                        <>
                                            <Td className="text-right tabular-nums">
                                                {line.unit_cost ?? '—'}
                                            </Td>
                                            <Td className="text-right tabular-nums">
                                                {line.total ?? '—'}
                                            </Td>
                                            <Td
                                                last
                                                className="text-right tabular-nums"
                                                data-test="receipt-line-cost"
                                            >
                                                {line.cost_after === null
                                                    ? '—'
                                                    : t(
                                                          'backoffice.receipts.show.cost_change',
                                                          {
                                                              before:
                                                                  line.cost_before ??
                                                                  '—',
                                                              after: line.cost_after,
                                                          },
                                                      )}
                                            </Td>
                                        </>
                                    )}
                                </TableRow>
                            ))}
                            {canSeeCosts && receipt.total !== null && (
                                <TableRow>
                                    <Td first className="font-medium">
                                        {t('backoffice.receipts.show.total')}
                                    </Td>
                                    <Td />
                                    <Td />
                                    <Td />
                                    <Td
                                        className="text-right font-medium tabular-nums"
                                        data-test="receipt-total"
                                    >
                                        {receipt.total}
                                    </Td>
                                    <Td
                                        last
                                        className="text-right text-muted-foreground tabular-nums"
                                    >
                                        {receipt.total_in_base &&
                                            t(
                                                'backoffice.receipts.show.total_in_base',
                                                {
                                                    currency: baseCurrency,
                                                    total: receipt.total_in_base,
                                                },
                                            )}
                                    </Td>
                                </TableRow>
                            )}
                        </TableBody>
                    </DataTable>
                </Card>
            </div>
        </>
    );
}

function ItemCell({ line }: { line: Line }) {
    const { t } = useTrans();

    return (
        <div className="flex flex-wrap items-start gap-2">
            <div>
                {line.name ? (
                    <Link
                        href={stockRoutes.show(line.variant_id)}
                        className="font-medium text-foreground hover:text-primary"
                    >
                        {line.name}
                    </Link>
                ) : (
                    <span className="text-muted-foreground">
                        {t('backoffice.receipts.show.removed_item')}
                    </span>
                )}
                {(line.sku || line.supplier_code) && (
                    <div className="text-[0.8125rem] text-muted-foreground">
                        {line.sku && (
                            <span className="font-mono">{line.sku}</span>
                        )}
                        {line.sku && line.supplier_code && ' · '}
                        {line.supplier_code &&
                            t('backoffice.receipts.show.code', {
                                code: line.supplier_code,
                            })}
                    </div>
                )}
            </div>
            {line.reversed && (
                <Badge variant="secondary" data-test="line-reversed">
                    {t('backoffice.receipts.show.reversed')}
                </Badge>
            )}
        </div>
    );
}

/**
 * Lines received by mistake come out in full with a new receipt (ADR 0028);
 * a quantity or cost is fixed by reversing the line and receiving it again.
 */
function ReverseDialog({ receipt }: { receipt: Props['receipt'] }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const open_lines = receipt.lines.filter((line) => !line.reversed);
    const form = useForm<{ id: string; line_ids: string[]; note: string }>({
        id: uuidv7(),
        line_ids: [],
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const chosen = form.data.line_ids.length;

    const toggle = (id: string, on: boolean): void => {
        form.setData(
            'line_ids',
            on
                ? [...form.data.line_ids, id]
                : form.data.line_ids.filter((other) => other !== id),
        );
    };

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.transform((data) => ({ ...data, note: data.note || null }));
        form.post(receipts.reverse.url(receipt.id), {
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.clearErrors();

                if (next) {
                    form.setData({ id: uuidv7(), line_ids: [], note: '' });
                }
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline" data-test="reverse-receipt">
                    <Undo2 />
                    {t('backoffice.receipts.show.reverse')}
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.receipts.show.reverse_title', {
                                number: receipt.number,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.receipts.show.reverse_description')}
                        </DialogDescription>
                    </DialogHeader>
                    <fieldset className="space-y-3">
                        {open_lines.map((line) => (
                            <div key={line.id} className="flex gap-3">
                                <Checkbox
                                    id={`reverse-${line.id}`}
                                    checked={form.data.line_ids.includes(
                                        line.id,
                                    )}
                                    onCheckedChange={(state) =>
                                        toggle(line.id, state === true)
                                    }
                                    data-test="reverse-line"
                                />
                                <Label
                                    htmlFor={`reverse-${line.id}`}
                                    className="block leading-snug font-normal"
                                >
                                    <span className="font-medium">
                                        {line.name ??
                                            t(
                                                'backoffice.receipts.show.removed_item',
                                            )}
                                    </span>
                                    <span className="block text-[0.8125rem] text-muted-foreground">
                                        {line.pack
                                            ? `${line.quantity} × ${line.pack} · `
                                            : ''}
                                        −{line.units}
                                    </span>
                                </Label>
                            </div>
                        ))}
                        <InputError
                            message={errors.line_ids ?? errors['line_ids.0']}
                        />
                    </fieldset>
                    <div className="grid gap-2">
                        <Label htmlFor="reverse-note">
                            {t('backoffice.receipts.show.reverse_note')}
                        </Label>
                        <textarea
                            id="reverse-note"
                            rows={2}
                            maxLength={500}
                            value={form.data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                            placeholder={t(
                                'backoffice.receipts.show.reverse_note_placeholder',
                            )}
                            aria-invalid={errors.note !== undefined}
                            className="min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-[0.9375rem] shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive"
                        />
                        <InputError message={errors.note} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={chosen === 0 || form.processing}
                            data-test="reverse-save"
                        >
                            {t('backoffice.receipts.show.reverse_save', {
                                count: chosen,
                            })}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

GoodsReceipt.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.receipts.title', href: receipts.index() },
    ],
};
