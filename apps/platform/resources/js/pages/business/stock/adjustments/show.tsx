import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, TriangleAlert } from 'lucide-react';
import {
    DataTable,
    TableBody,
    TableHead,
    TableRow,
    Td,
    Th,
} from '@/components/data-table';
import Heading from '@/components/heading';
import { signed } from '@/components/stock/stock-status';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { cn } from '@/lib/utils';
import stockRoutes, { index as stockIndex } from '@/routes/business/stock';
import adjustmentRoutes from '@/routes/business/stock/adjustments';

type Line = {
    variant_id: string;
    /** Null when the item is no longer in the products. */
    name: string | null;
    sku: string | null;
    unit: string | null;
    change: string;
    counted: string | null;
    value: string | null;
};

type Props = {
    adjustment: {
        id: string;
        at: string;
        shop: string | null;
        reason: string;
        note: string | null;
        by: string | null;
        approved_by: string | null;
        via: string | null;
        lines: Line[];
        value: string | null;
        uncosted: number;
        /** What the server found about a till's adjustment (ADR 0027 part 8). */
        flags: { reason: string; label: string }[];
    };
    canSeeCosts: boolean;
    baseCurrency: string;
};

/**
 * INV-03, ADR 0027: one adjustment: who made it, where and why, and each
 * item's change (and the count, when the count was set). Never edited.
 */
export default function StockAdjustment({
    adjustment,
    canSeeCosts,
    baseCurrency,
}: Props) {
    const { t } = useTrans();
    const reason = t(`backoffice.stock.reasons.${adjustment.reason}`);
    const counted = adjustment.lines.some((line) => line.counted !== null);
    const person = adjustment.by ?? '—';
    const when = formatMoment(adjustment.at);

    return (
        <>
            <Head
                title={t('backoffice.stock.adjustment.title', {
                    reason,
                    shop: adjustment.shop ?? '',
                })}
            />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('backoffice.stock.adjustment.title', {
                            reason,
                            shop: adjustment.shop ?? '',
                        })}
                        description={
                            adjustment.via
                                ? t(
                                      'backoffice.stock.adjustment.made_on_till',
                                      {
                                          person,
                                          till: adjustment.via,
                                          when,
                                      },
                                  )
                                : t('backoffice.stock.adjustment.made', {
                                      person,
                                      when,
                                  })
                        }
                    />
                    <Button variant="secondary" asChild>
                        <Link href={adjustmentRoutes.index()}>
                            <ArrowLeft />
                            {t('backoffice.stock.adjustment.back')}
                        </Link>
                    </Button>
                </div>

                {adjustment.flags.length > 0 && (
                    <Alert
                        className="border-warning/40 [&>svg]:text-warning"
                        data-test="adjustment-flags"
                    >
                        <TriangleAlert />
                        <AlertTitle>
                            {t('backoffice.stock.adjustment.flags_title')}
                        </AlertTitle>
                        <AlertDescription>
                            <ul className="list-disc pl-5">
                                {adjustment.flags.map((flag) => (
                                    <li key={flag.reason}>{flag.label}</li>
                                ))}
                            </ul>
                            <p>{t('backoffice.stock.adjustment.flags_hint')}</p>
                        </AlertDescription>
                    </Alert>
                )}

                {(adjustment.note || adjustment.approved_by) && (
                    <Card className="gap-2 px-6 py-4">
                        {adjustment.note && (
                            <div data-test="adjustment-note">
                                <div className="text-[0.8125rem] text-muted-foreground">
                                    {t('backoffice.stock.adjustment.note')}
                                </div>
                                <p className="whitespace-pre-line">
                                    {adjustment.note}
                                </p>
                            </div>
                        )}
                        {adjustment.approved_by && (
                            <p className="text-[0.9375rem] text-muted-foreground">
                                {t('backoffice.stock.adjustment.approved_by', {
                                    person: adjustment.approved_by,
                                })}
                            </p>
                        )}
                    </Card>
                )}

                <Card className="gap-0 py-0">
                    <h2 className="p-6 text-lg font-medium">
                        {t('backoffice.stock.adjustment.lines')}
                    </h2>
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.stock.adjustment.columns.item')}
                            </Th>
                            {counted && (
                                <Th className="text-right">
                                    {t(
                                        'backoffice.stock.adjustment.columns.counted',
                                    )}
                                </Th>
                            )}
                            <Th last={!canSeeCosts} className="text-right">
                                {t(
                                    'backoffice.stock.adjustment.columns.change',
                                )}
                            </Th>
                            {canSeeCosts && (
                                <Th last className="text-right">
                                    {t(
                                        'backoffice.stock.adjustment.columns.value',
                                        { currency: baseCurrency },
                                    )}
                                </Th>
                            )}
                        </TableHead>
                        <TableBody>
                            {adjustment.lines.map((line) => (
                                <TableRow
                                    key={line.variant_id}
                                    data-test="adjustment-line"
                                >
                                    <Td first>
                                        {line.name ? (
                                            <Link
                                                href={stockRoutes.show(
                                                    line.variant_id,
                                                )}
                                                className="font-medium text-foreground hover:text-primary"
                                            >
                                                {line.name}
                                            </Link>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'backoffice.stock.adjustment.removed_item',
                                                )}
                                            </span>
                                        )}
                                        {line.sku && (
                                            <div className="font-mono text-[0.8125rem] text-muted-foreground">
                                                {line.sku}
                                            </div>
                                        )}
                                    </Td>
                                    {counted && (
                                        <Td className="text-right tabular-nums">
                                            {line.counted ?? '—'}
                                        </Td>
                                    )}
                                    <Td
                                        last={!canSeeCosts}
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
                            {canSeeCosts && adjustment.value !== null && (
                                <TableRow>
                                    <Td first className="font-medium">
                                        {t('backoffice.stock.adjustment.total')}
                                    </Td>
                                    {counted && <Td />}
                                    <Td />
                                    <Td
                                        last
                                        className="text-right font-medium tabular-nums"
                                    >
                                        <span data-test="adjustment-value">
                                            {adjustment.value}
                                        </span>
                                    </Td>
                                </TableRow>
                            )}
                        </TableBody>
                    </DataTable>
                    {canSeeCosts && adjustment.uncosted > 0 && (
                        <p className="border-t px-6 py-4 text-[0.8125rem] text-muted-foreground">
                            {t('backoffice.stock.adjustment.uncosted', {
                                count: adjustment.uncosted,
                            })}
                        </p>
                    )}
                </Card>
            </div>
        </>
    );
}

StockAdjustment.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        {
            title: 'backoffice.stock.adjustments_page.title',
            href: adjustmentRoutes.index(),
        },
    ],
};
