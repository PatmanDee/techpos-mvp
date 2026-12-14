import { router, useForm } from '@inertiajs/react';
import { MessageCircle, Plus } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { wallet as sendWallet } from '@/routes/business/customers/messages';
import { adjust } from '@/routes/business/customers/wallet';

type Amount = { currency: string; minor: number; amount: string };

export type WalletEntry = {
    id: string;
    kind: string;
    amount: Amount;
    note: string | null;
    at: string;
};

export type Wallet = {
    balances: Amount[];
    entries: WalletEntry[];
    currencies: string[];
    can_adjust: boolean;
    /** WAL-04: they have a number and agreed to messages (CUS-02). */
    can_message: boolean;
};

const money = (value: Amount): string => `${value.currency} ${value.amount}`;

/**
 * WAL-01, ADR 0032: a customer's store credit, one balance per currency,
 * the latest entries, and (with "Adjust a customer's store credit") an
 * adjustment with a note.
 */
export function WalletCard({
    customerId,
    customerName,
    wallet,
}: {
    customerId: string;
    customerName: string;
    wallet: Wallet;
}) {
    const { t } = useTrans();
    const [adjusting, setAdjusting] = useState(false);
    const [sending, setSending] = useState(false);
    const [link, setLink] = useState<string | null>(null);
    const overdrawn = wallet.balances.some((balance) => balance.minor < 0);

    // ADR 0032 part 9: the server flashes the wa.me link to open.
    useEffect(
        () =>
            router.on('flash', (event) => {
                const flash = (event as CustomEvent).detail?.flash;
                const sent = flash?.whatsapp as string | undefined;

                if (typeof sent === 'string') {
                    setLink(sent);
                }
            }),
        [],
    );

    const send = (): void => {
        router.post(
            sendWallet(customerId).url,
            { key: crypto.randomUUID() },
            {
                preserveScroll: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <Card data-test="customer-wallet">
            <CardHeader className="flex flex-row items-start justify-between gap-4">
                <div className="grid gap-1.5">
                    <CardTitle>{t('backoffice.wallet.title')}</CardTitle>
                    <CardDescription>
                        {t('backoffice.wallet.description')}
                    </CardDescription>
                </div>
                <div className="flex flex-wrap justify-end gap-2">
                    {wallet.can_message && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={send}
                            disabled={sending}
                            title={t('backoffice.wallet.send_hint')}
                            data-test="send-wallet"
                        >
                            {sending ? <Spinner /> : <MessageCircle />}
                            {t('backoffice.wallet.send')}
                        </Button>
                    )}
                    {wallet.can_adjust && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setAdjusting(true)}
                            data-test="adjust-wallet"
                        >
                            <Plus />
                            {t('backoffice.wallet.adjust.open')}
                        </Button>
                    )}
                </div>
            </CardHeader>
            <CardContent className="space-y-5">
                {wallet.balances.length === 0 ? (
                    <p className="text-muted-foreground">
                        {t('backoffice.wallet.none')}
                    </p>
                ) : (
                    <ul className="flex flex-wrap gap-x-8 gap-y-2">
                        {wallet.balances.map((balance) => (
                            <li
                                key={balance.currency}
                                className="text-2xl font-medium tabular-nums"
                                data-test="wallet-balance"
                            >
                                {money(balance)}
                                {balance.minor < 0 && (
                                    <Badge
                                        variant="destructive"
                                        className="ml-2 align-middle"
                                    >
                                        {t('backoffice.wallet.overdrawn')}
                                    </Badge>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {overdrawn && (
                    <p className="text-[0.875rem] text-muted-foreground">
                        {t('backoffice.wallet.overdrawn_hint')}
                    </p>
                )}
                {wallet.entries.length > 0 && (
                    <div className="space-y-2">
                        <div className="text-[0.8125rem] text-muted-foreground">
                            {t('backoffice.wallet.latest')}
                        </div>
                        <ul className="divide-y">
                            {wallet.entries.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="flex flex-wrap items-baseline justify-between gap-x-4 py-2"
                                    data-test="wallet-entry"
                                >
                                    <div className="min-w-0">
                                        <div>
                                            {t(
                                                `backoffice.wallet.kinds.${entry.kind}`,
                                            )}
                                        </div>
                                        <div className="text-[0.8125rem] break-words text-muted-foreground">
                                            {formatMoment(entry.at)}
                                            {entry.note && ` · ${entry.note}`}
                                        </div>
                                    </div>
                                    <div className="whitespace-nowrap tabular-nums">
                                        {entry.amount.minor > 0 ? '+' : ''}
                                        {money(entry.amount)}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </CardContent>
            <Dialog
                open={link !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setLink(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.wallet.send_title', {
                                name: customerName,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.wallet.send_description')}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setLink(null)}>
                            {t('backoffice.wallet.send_close')}
                        </Button>
                        {link !== null && (
                            <Button asChild>
                                <a
                                    href={link}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    onClick={() => setLink(null)}
                                    data-test="open-whatsapp"
                                >
                                    <MessageCircle />
                                    {t('backoffice.wallet.send_open')}
                                </a>
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {wallet.can_adjust && (
                <AdjustDialog
                    customerId={customerId}
                    customerName={customerName}
                    currencies={wallet.currencies}
                    open={adjusting}
                    onOpenChange={setAdjusting}
                />
            )}
        </Card>
    );
}

function AdjustDialog({
    customerId,
    customerName,
    currencies,
    open,
    onOpenChange,
}: {
    customerId: string;
    customerName: string;
    currencies: string[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const fresh = () => ({
        currency: currencies[0] ?? '',
        amount: '',
        direction: 'credit',
        note: '',
        key: crypto.randomUUID(),
    });
    const form = useForm(fresh());

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.post(adjust.url(customerId), {
            preserveScroll: true,
            onSuccess: () => {
                onOpenChange(false);
                form.setData(fresh());
            },
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);
                form.setData(fresh());
                form.clearErrors();
            }}
        >
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {t('backoffice.wallet.adjust.title', {
                                name: customerName,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.wallet.adjust.description')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label>{t('backoffice.wallet.adjust.direction')}</Label>
                        <ToggleGroup
                            type="single"
                            variant="outline"
                            value={form.data.direction}
                            onValueChange={(value) =>
                                value !== '' && form.setData('direction', value)
                            }
                            className="w-full"
                        >
                            <ToggleGroupItem
                                value="credit"
                                className="flex-1"
                                data-test="wallet-credit"
                            >
                                {t('backoffice.wallet.adjust.credit')}
                            </ToggleGroupItem>
                            <ToggleGroupItem
                                value="debit"
                                className="flex-1"
                                data-test="wallet-debit"
                            >
                                {t('backoffice.wallet.adjust.debit')}
                            </ToggleGroupItem>
                        </ToggleGroup>
                        <InputError message={form.errors.direction} />
                    </div>
                    <div className="grid grid-cols-[7rem_1fr] gap-3">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="wallet-currency">
                                {t('backoffice.wallet.adjust.currency')}
                            </Label>
                            <Select
                                value={form.data.currency}
                                onValueChange={(value) =>
                                    form.setData('currency', value)
                                }
                            >
                                <SelectTrigger
                                    id="wallet-currency"
                                    className="w-full"
                                    aria-invalid={
                                        form.errors.currency !== undefined
                                    }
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
                            <InputError message={form.errors.currency} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="wallet-amount">
                                {t('backoffice.wallet.adjust.amount')}
                            </Label>
                            <Input
                                id="wallet-amount"
                                inputMode="decimal"
                                autoComplete="off"
                                placeholder="0.00"
                                className="tabular-nums"
                                value={form.data.amount}
                                onChange={(e) =>
                                    form.setData('amount', e.target.value)
                                }
                                aria-invalid={form.errors.amount !== undefined}
                                data-test="wallet-amount"
                            />
                            <InputError message={form.errors.amount} />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="wallet-note">
                            {t('backoffice.wallet.adjust.note')}
                        </Label>
                        <Input
                            id="wallet-note"
                            autoComplete="off"
                            maxLength={255}
                            value={form.data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                            aria-invalid={form.errors.note !== undefined}
                            aria-describedby="wallet-note-hint"
                            data-test="wallet-note"
                        />
                        <p
                            id="wallet-note-hint"
                            className="text-[0.8125rem] text-muted-foreground"
                        >
                            {t('backoffice.wallet.adjust.note_hint')}
                        </p>
                        <InputError message={form.errors.note} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('backoffice.wallet.adjust.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            data-test="save-wallet-adjustment"
                        >
                            {form.processing && <Spinner />}
                            {t('backoffice.wallet.adjust.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
