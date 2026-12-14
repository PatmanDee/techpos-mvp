import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    ArchiveRestore,
    Download,
    MessageCircle,
    MessageCircleOff,
    SquarePen,
    Trash2,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { CreditCard } from '@/components/customers/credit-card';
import type { Credit } from '@/components/customers/credit-card';
import { WalletCard } from '@/components/customers/wallet-card';
import type { Wallet } from '@/components/customers/wallet-card';
import {
    DataTable,
    EmptyRow,
    InitialsTile,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Badge } from '@/components/ui/badge';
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
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import customers from '@/routes/business/customers';

type Amount = { currency: string; minor: number; amount: string };

type Customer = {
    id: string;
    name: string;
    phone: string | null;
    email: string | null;
    address: string | null;
    tin: string | null;
    vat_number: string | null;
    notes: string | null;
    group: string | null;
    own_level: string | null;
    buys_at: string | null;
    consents_details: boolean;
    consents_messages: boolean;
    created_via: 'till' | 'backoffice';
    created_at: string | null;
    archived: boolean;
};

type Purchase = {
    id: string;
    receipt_number: string;
    at: string;
    total: Amount;
    refunded: Amount | null;
    voided: boolean;
};

type Consent = {
    purpose: 'details' | 'messages';
    granted: boolean;
    source: 'till' | 'backoffice' | 'erasure';
    by: string | null;
    device: string | null;
    at: string;
};

type Props = {
    customer: Customer;
    spend: {
        in_base: Amount;
        per_currency: Amount[];
        sales: number;
        last_at: string | null;
    };
    purchases: { data: Purchase[]; pagination: Pagination };
    consents: Consent[];
    wallet: Wallet;
    credit: Credit;
    can: { manage: boolean; erase: boolean };
};

const money = (value: Amount): string => `${value.currency} ${value.amount}`;

/**
 * CUS-01 to CUS-05, ADR 0031: one customer. Their details and the level
 * they buy at; what they spent, in the base currency and per currency,
 * with their purchases; their store credit (WAL-01, ADR 0032); their
 * credit book (CRD-01 to CRD-03, ADR 0033); their
 * consent and its history, with the switch for messages; and downloading
 * or erasing their data on request.
 */
export default function CustomerShow({
    customer,
    spend,
    purchases,
    consents,
    wallet,
    credit,
    can,
}: Props) {
    const { t } = useTrans();
    const pageHref = usePageHref();
    const [erasing, setErasing] = useState(false);
    const field = (label: string, value: string | null) => (
        <div className="grid gap-0.5">
            <dt className="text-[0.8125rem] text-muted-foreground">{label}</dt>
            <dd className="break-words">
                {value ?? t('backoffice.customers.show.none')}
            </dd>
        </div>
    );

    return (
        <>
            <Head title={customer.name} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start gap-4">
                    <InitialsTile id={customer.id} name={customer.name} />
                    <div className="min-w-0 flex-1">
                        <Heading
                            title={customer.name}
                            description={t(
                                `backoffice.customers.show.added_via.${customer.created_via}`,
                            )}
                        />
                        {customer.archived && (
                            <Badge variant="secondary">
                                {t('backoffice.customers.show.archived')}
                            </Badge>
                        )}
                    </div>
                    {can.manage && (
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <Link href={customers.edit(customer.id)}>
                                    <SquarePen />
                                    {t('backoffice.customers.show.edit')}
                                </Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <a
                                    href={customers.export.url(customer.id)}
                                    data-test="download-customer"
                                >
                                    <Download />
                                    {t('backoffice.customers.show.download')}
                                </a>
                            </Button>
                            {customer.archived ? (
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            customers.restore.url(customer.id),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <ArchiveRestore />
                                    {t('backoffice.customers.show.restore')}
                                </Button>
                            ) : (
                                <ConfirmAction
                                    url={customers.archive.url(customer.id)}
                                    errorKey="customer"
                                    title={t(
                                        'backoffice.customers.archive_title',
                                        { name: customer.name },
                                    )}
                                    description={t(
                                        'backoffice.customers.archive_description',
                                    )}
                                    confirmLabel={t(
                                        'backoffice.customers.show.archive',
                                    )}
                                    trigger={
                                        <Button variant="outline">
                                            {t(
                                                'backoffice.customers.show.archive',
                                            )}
                                        </Button>
                                    }
                                />
                            )}
                            {can.erase && (
                                <Button
                                    variant="destructive"
                                    onClick={() => setErasing(true)}
                                    data-test="erase-customer"
                                >
                                    <Trash2 />
                                    {t('backoffice.customers.show.erase')}
                                </Button>
                            )}
                        </div>
                    )}
                </div>

                <div className="grid gap-6 lg:grid-cols-3">
                    <Card className="lg:col-span-1">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.customers.show.details')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="grid gap-4 text-[0.9375rem]">
                                {field(
                                    t('backoffice.customers.show.phone'),
                                    customer.phone,
                                )}
                                {field(
                                    t('backoffice.customers.show.email'),
                                    customer.email,
                                )}
                                {field(
                                    t('backoffice.customers.show.address'),
                                    customer.address,
                                )}
                                {field(
                                    t('backoffice.customers.show.group'),
                                    customer.group,
                                )}
                                {field(
                                    t('backoffice.customers.show.buys_at'),
                                    customer.buys_at ??
                                        t('backoffice.customers.show.retail'),
                                )}
                                {field(
                                    t('backoffice.customers.show.tin'),
                                    customer.tin,
                                )}
                                {field(
                                    t('backoffice.customers.show.vat_number'),
                                    customer.vat_number,
                                )}
                                {field(
                                    t('backoffice.customers.show.notes'),
                                    customer.notes,
                                )}
                            </dl>
                        </CardContent>
                    </Card>

                    <div className="space-y-6 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('backoffice.customers.show.spend_title')}
                                </CardTitle>
                                <CardDescription>
                                    {t('backoffice.customers.show.spend_hint')}
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-6 sm:grid-cols-2">
                                <div>
                                    <div className="text-[0.8125rem] text-muted-foreground">
                                        {t(
                                            'backoffice.customers.show.spend_total',
                                        )}
                                    </div>
                                    <div
                                        className="text-2xl font-medium tabular-nums"
                                        data-test="customer-spend"
                                    >
                                        {money(spend.in_base)}
                                    </div>
                                    <div className="text-[0.875rem] text-muted-foreground">
                                        {t(
                                            'backoffice.customers.show.sales_count',
                                            { count: spend.sales },
                                        )}
                                        {spend.last_at &&
                                            ` · ${t('backoffice.customers.show.last_visit', { date: formatMoment(spend.last_at) })}`}
                                    </div>
                                </div>
                                {spend.per_currency.length > 0 && (
                                    <div>
                                        <div className="text-[0.8125rem] text-muted-foreground">
                                            {t(
                                                'backoffice.customers.show.per_currency',
                                            )}
                                        </div>
                                        <ul className="mt-1 space-y-0.5 tabular-nums">
                                            {spend.per_currency.map((value) => (
                                                <li key={value.currency}>
                                                    {money(value)}
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        <WalletCard
                            customerId={customer.id}
                            customerName={customer.name}
                            wallet={wallet}
                        />

                        <CreditCard
                            customerId={customer.id}
                            customerName={customer.name}
                            credit={credit}
                        />

                        <ConsentCard
                            customer={customer}
                            consents={consents}
                            manage={can.manage}
                        />
                    </div>
                </div>

                <Card className="gap-0 py-0">
                    <CardHeader className="px-6 py-4">
                        <CardTitle>
                            {t('backoffice.customers.show.purchases')}
                        </CardTitle>
                    </CardHeader>
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.customers.show.receipt')}
                            </Th>
                            <Th>{t('backoffice.customers.show.date')}</Th>
                            <Th className="text-right">
                                {t('backoffice.customers.show.total')}
                            </Th>
                            <Th last className="text-right">
                                {t('backoffice.customers.show.refunded')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {purchases.data.length === 0 && (
                                <EmptyRow columns={4}>
                                    <p className="py-6 text-muted-foreground">
                                        {t(
                                            'backoffice.customers.show.no_purchases',
                                        )}
                                    </p>
                                </EmptyRow>
                            )}
                            {purchases.data.map((purchase) => (
                                <TableRow
                                    key={purchase.id}
                                    data-test="customer-purchase"
                                >
                                    <Td first className="tabular-nums">
                                        {purchase.receipt_number}
                                        {purchase.voided && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-2"
                                            >
                                                {t(
                                                    'backoffice.customers.show.voided',
                                                )}
                                            </Badge>
                                        )}
                                    </Td>
                                    <Td className="whitespace-nowrap">
                                        {formatMoment(purchase.at)}
                                    </Td>
                                    <Td className="text-right whitespace-nowrap tabular-nums">
                                        {money(purchase.total)}
                                    </Td>
                                    <Td
                                        last
                                        className="text-right whitespace-nowrap tabular-nums"
                                    >
                                        {purchase.refunded
                                            ? money(purchase.refunded)
                                            : t(
                                                  'backoffice.customers.show.none',
                                              )}
                                    </Td>
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>
                    <TableFooter
                        pagination={purchases.pagination}
                        href={pageHref}
                    />
                </Card>
            </div>

            {can.erase && (
                <EraseDialog
                    customer={customer}
                    open={erasing}
                    onOpenChange={setErasing}
                />
            )}
        </>
    );
}

function ConsentCard({
    customer,
    consents,
    manage,
}: {
    customer: Customer;
    consents: Consent[];
    manage: boolean;
}) {
    const { t } = useTrans();
    const change = (granted: boolean): void =>
        router.post(
            customers.consent.url(customer.id),
            { purpose: 'messages', granted },
            { preserveScroll: true },
        );

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {t('backoffice.customers.show.consent_title')}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-5">
                <ul className="space-y-2 text-[0.9375rem]">
                    {(['details', 'messages'] as const).map((purpose) => {
                        const granted =
                            purpose === 'details'
                                ? customer.consents_details
                                : customer.consents_messages;

                        return (
                            <li
                                key={purpose}
                                className="flex items-center justify-between gap-3"
                            >
                                <span>
                                    {t(
                                        `backoffice.customers.show.purposes.${purpose}`,
                                    )}
                                </span>
                                <Badge
                                    variant={granted ? 'default' : 'secondary'}
                                >
                                    {granted
                                        ? t('backoffice.customers.show.granted')
                                        : t(
                                              'backoffice.customers.show.withdrawn',
                                          )}
                                </Badge>
                            </li>
                        );
                    })}
                </ul>

                {manage && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => change(!customer.consents_messages)}
                        data-test="toggle-messages"
                    >
                        {customer.consents_messages ? (
                            <MessageCircleOff />
                        ) : (
                            <MessageCircle />
                        )}
                        {customer.consents_messages
                            ? t('backoffice.customers.show.messages_stop')
                            : t('backoffice.customers.show.messages_start')}
                    </Button>
                )}

                <div>
                    <h3 className="mb-2 text-[0.8125rem] font-medium text-muted-foreground uppercase">
                        {t('backoffice.customers.show.consent_history')}
                    </h3>
                    <ol className="space-y-2 text-[0.875rem]">
                        {consents.map((consent, index) => (
                            <li key={index} className="flex flex-wrap gap-x-2">
                                <span className="font-medium">
                                    {t(
                                        `backoffice.customers.show.purposes.${consent.purpose}`,
                                    )}
                                    :{' '}
                                    {consent.granted
                                        ? t('backoffice.customers.show.granted')
                                        : t(
                                              'backoffice.customers.show.withdrawn',
                                          )}
                                </span>
                                <span className="text-muted-foreground">
                                    {[
                                        t(
                                            `backoffice.customers.show.sources.${consent.source}`,
                                        ),
                                        consent.by &&
                                            t('backoffice.customers.show.by', {
                                                name: consent.by,
                                            }),
                                        consent.device &&
                                            t(
                                                'backoffice.customers.show.on_device',
                                                { device: consent.device },
                                            ),
                                        formatMoment(consent.at),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </li>
                        ))}
                    </ol>
                </div>
            </CardContent>
        </Card>
    );
}

function EraseDialog({
    customer,
    open,
    onOpenChange,
}: {
    customer: Customer;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const form = useForm({ password: '', confirm: '' });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(customers.erase.url(customer.id), {
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.customers.erase.title', {
                                name: customer.name,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.customers.erase.description')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="erase-confirm">
                            {t('backoffice.customers.erase.confirm')}
                        </Label>
                        <Input
                            id="erase-confirm"
                            autoComplete="off"
                            placeholder={customer.name}
                            value={form.data.confirm}
                            onChange={(e) =>
                                form.setData('confirm', e.target.value)
                            }
                            aria-invalid={form.errors.confirm !== undefined}
                        />
                        <InputError message={form.errors.confirm} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="erase-password">
                            {t('backoffice.customers.erase.password')}
                        </Label>
                        <PasswordInput
                            id="erase-password"
                            autoComplete="current-password"
                            value={form.data.password}
                            onChange={(e) =>
                                form.setData('password', e.target.value)
                            }
                            aria-invalid={form.errors.password !== undefined}
                        />
                        <InputError message={form.errors.password} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('backoffice.customers.erase.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing}
                            data-test="confirm-erase"
                        >
                            {form.processing && <Spinner />}
                            {t('backoffice.customers.erase.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

CustomerShow.layout = {
    breadcrumbs: [
        { title: 'backoffice.customers.title', href: customers.index() },
    ],
};
