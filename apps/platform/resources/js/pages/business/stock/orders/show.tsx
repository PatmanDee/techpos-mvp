import { Head, Link } from '@inertiajs/react';
import {
    ArrowLeft,
    Check,
    Copy,
    Info,
    MessageCircle,
    PackagePlus,
} from 'lucide-react';
import { useState } from 'react';
import {
    DataTable,
    TableBody,
    TableHead,
    TableRow,
    Td,
    Th,
} from '@/components/data-table';
import Heading from '@/components/heading';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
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
    /** The pack asked for, or null for single units. */
    pack: string | null;
    factor: string;
    quantity: string;
    /** Base units asked for. */
    units: string;
    supplier_code: string | null;
    /** The shop's level when the order was sent. */
    level: string;
    low_at: string | null;
};

type Props = {
    order: {
        id: string;
        number: string;
        at: string;
        shop: string | null;
        supplier: { id: string; name: string } | null;
        /** The supplier's WhatsApp at the time; null: the owner picks the chat. */
        sent_to: string | null;
        note: string | null;
        by: string | null;
        lines: Line[];
        receipts: { id: string; number: string }[];
    };
    /** The text the supplier reads. */
    message: string;
    /** wa.me link that opens the message in the owner's own WhatsApp. */
    link: string;
    canReceive: boolean;
};

/**
 * SUP-09, ADR 0028 part 10: one order to a supplier. Open WhatsApp sends it
 * from the owner's own phone or WhatsApp Web, with the text typed in;
 * ZimOrbit sends nothing itself and cannot tell whether it went. Copy the
 * text for any other chat. When the goods come, receive them against it.
 */
export default function SupplierOrder({
    order,
    message,
    link,
    canReceive,
}: Props) {
    const { t } = useTrans();
    const [copied, setCopied] = useState(false);

    const copy = (): void => {
        void navigator.clipboard?.writeText(message).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        });
    };

    return (
        <>
            <Head title={order.number} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('backoffice.orders.show.title', {
                            number: order.number,
                        })}
                        description={[
                            t('backoffice.orders.show.subtitle', {
                                supplier: order.supplier?.name ?? '—',
                                shop: order.shop ?? '',
                            }),
                            t('backoffice.orders.show.made', {
                                person: order.by ?? '—',
                                when: formatMoment(order.at),
                            }),
                        ].join(' · ')}
                    />
                    <div className="flex flex-wrap gap-2">
                        {canReceive && (
                            <Button
                                variant="outline"
                                asChild
                                data-test="receive-order"
                            >
                                <Link
                                    href={receipts.create({
                                        query: { order_id: order.id },
                                    })}
                                >
                                    <PackagePlus />
                                    {t('backoffice.orders.show.receive')}
                                </Link>
                            </Button>
                        )}
                        <Button variant="secondary" asChild>
                            <Link href={orders.index()}>
                                <ArrowLeft />
                                {t('backoffice.orders.show.back')}
                            </Link>
                        </Button>
                    </div>
                </div>

                <Alert data-test="order-receipts">
                    <Info />
                    <AlertDescription>
                        {order.receipts.length === 0 ? (
                            t('backoffice.orders.show.not_received')
                        ) : (
                            <span>
                                {t('backoffice.orders.show.receipts')}{' '}
                                {order.receipts.map((receipt, i) => (
                                    <span key={receipt.id}>
                                        {i > 0 && ', '}
                                        <Link
                                            href={receipts.show(receipt.id)}
                                            className="font-mono text-primary hover:underline"
                                        >
                                            {receipt.number}
                                        </Link>
                                    </span>
                                ))}
                            </span>
                        )}
                    </AlertDescription>
                </Alert>

                <div className="grid gap-6 lg:grid-cols-5">
                    <Card className="gap-0 py-0 lg:col-span-3">
                        <h2 className="p-6 text-lg font-medium">
                            {t('backoffice.orders.show.lines')}
                        </h2>
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    {t('backoffice.orders.show.columns.item')}
                                </Th>
                                <Th className="text-right">
                                    {t(
                                        'backoffice.orders.show.columns.quantity',
                                    )}
                                </Th>
                                <Th className="text-right">
                                    {t('backoffice.orders.show.columns.units')}
                                </Th>
                                <Th last className="text-right">
                                    {t('backoffice.orders.show.columns.level')}
                                </Th>
                            </TableHead>
                            <TableBody>
                                {order.lines.map((line) => (
                                    <TableRow
                                        key={line.id}
                                        data-test="order-line"
                                    >
                                        <Td first>
                                            <ItemCell line={line} />
                                        </Td>
                                        <Td className="text-right tabular-nums">
                                            {line.quantity}
                                            {line.pack && (
                                                <div className="text-[0.8125rem] text-muted-foreground">
                                                    {t(
                                                        'backoffice.orders.show.pack_of',
                                                        {
                                                            pack: line.pack,
                                                            factor: line.factor,
                                                        },
                                                    )}
                                                </div>
                                            )}
                                        </Td>
                                        <Td className="text-right tabular-nums">
                                            {line.units}
                                        </Td>
                                        <Td
                                            last
                                            className="text-right tabular-nums"
                                        >
                                            {line.level}
                                            {line.low_at !== null && (
                                                <div className="text-[0.8125rem] text-muted-foreground">
                                                    {t(
                                                        'backoffice.orders.show.low_at',
                                                        { level: line.low_at },
                                                    )}
                                                </div>
                                            )}
                                        </Td>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </DataTable>
                    </Card>

                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.orders.show.send_title')}
                            </CardTitle>
                            <CardDescription>
                                {order.sent_to
                                    ? t('backoffice.orders.show.sent_to', {
                                          number: order.sent_to,
                                      })
                                    : t('backoffice.orders.show.no_number')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <pre
                                className="max-h-96 overflow-auto rounded-md bg-muted p-4 font-sans text-sm whitespace-pre-wrap"
                                data-test="order-message"
                            >
                                {message}
                            </pre>
                            <p className="text-[0.8125rem] text-muted-foreground">
                                {t('backoffice.orders.show.send_hint')}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button asChild data-test="open-whatsapp">
                                    <a
                                        href={link}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        <MessageCircle />
                                        {t('backoffice.orders.show.send')}
                                    </a>
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={copy}
                                    data-test="copy-order"
                                >
                                    {copied ? <Check /> : <Copy />}
                                    {copied
                                        ? t('backoffice.orders.show.copied')
                                        : t('backoffice.orders.show.copy')}
                                </Button>
                            </div>
                            {order.note && (
                                <div data-test="order-note">
                                    <div className="text-[0.8125rem] text-muted-foreground">
                                        {t('backoffice.orders.show.note')}
                                    </div>
                                    <p className="whitespace-pre-line">
                                        {order.note}
                                    </p>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

function ItemCell({ line }: { line: Line }) {
    const { t } = useTrans();

    return (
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
                    {t('backoffice.orders.show.removed_item')}
                </span>
            )}
            {(line.sku || line.supplier_code) && (
                <div className="text-[0.8125rem] text-muted-foreground">
                    {line.sku && <span className="font-mono">{line.sku}</span>}
                    {line.sku && line.supplier_code && ' · '}
                    {line.supplier_code &&
                        t('backoffice.orders.show.code', {
                            code: line.supplier_code,
                        })}
                </div>
            )}
        </div>
    );
}

SupplierOrder.layout = {
    breadcrumbs: [
        { title: 'backoffice.stock.title', href: stockIndex() },
        { title: 'backoffice.orders.title', href: orders.index() },
    ],
};
