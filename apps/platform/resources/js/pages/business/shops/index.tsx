import { Head, useForm } from '@inertiajs/react';
import {
    Archive,
    Hash,
    Lock,
    MapPin,
    Monitor,
    Plus,
    Smartphone,
    SquarePen,
    Store,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { IconTile, SummaryFigures } from '@/components/data-table';
import { RowActions } from '@/components/row-actions';
import Heading from '@/components/heading';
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
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useDialogState } from '@/hooks/use-dialog-state';
import { useTrans } from '@/hooks/use-trans';
import counters from '@/routes/business/counters';
import shops, { index } from '@/routes/business/shops';

type CounterRow = {
    id: string;
    name: string;
    archived: boolean;
    devices: number;
};

type Shop = {
    id: string;
    name: string;
    code: string;
    address: string | null;
    archived: boolean;
    code_locked: boolean;
    devices: number;
    counters: CounterRow[];
};

/**
 * ONB-04, LOC-01, ADR 0024: the shops, a card each like the price levels:
 * its short code, address and devices, and its counters (the till points
 * inside it). Figures above, a dashed card to add a shop, and archived
 * shops at the end. Edit and Archive are in each "⋮" menu.
 */
export default function Shops({ shops: list }: { shops: Shop[] }) {
    const { t } = useTrans();
    const [adding, setAdding] = useState(false);
    const active = list.filter((shop) => !shop.archived);
    const archived = list.filter((shop) => shop.archived);
    const counterCount = active.reduce(
        (sum, shop) =>
            sum + shop.counters.filter((counter) => !counter.archived).length,
        0,
    );
    const deviceCount = active.reduce((sum, shop) => sum + shop.devices, 0);

    return (
        <>
            <Head title={t('backoffice.shops.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.shops.title')}
                    description={t('backoffice.shops.description')}
                    hint={t('backoffice.shops.counter_term')}
                />

                <SummaryFigures
                    figures={[
                        {
                            key: 'shops',
                            label: t('backoffice.shops.summary.shops'),
                            value: active.length,
                            icon: Store,
                            tone: 'bg-primary/16 text-primary',
                        },
                        {
                            key: 'counters',
                            label: t('backoffice.shops.summary.counters'),
                            value: counterCount,
                            icon: Monitor,
                            tone: 'bg-info/16 text-info',
                        },
                        {
                            key: 'devices',
                            label: t('backoffice.shops.summary.devices'),
                            value: deviceCount,
                            icon: Smartphone,
                            tone: 'bg-success/16 text-success',
                        },
                        {
                            key: 'archived',
                            label: t('backoffice.shops.summary.archived'),
                            value: archived.length,
                            icon: Archive,
                            tone: 'bg-secondary text-secondary-foreground',
                        },
                    ]}
                />

                <div className="grid items-start gap-6 md:grid-cols-2 xl:grid-cols-3">
                    {active.map((shop) => (
                        <ShopCard key={shop.id} shop={shop} />
                    ))}

                    <button
                        type="button"
                        onClick={() => setAdding(true)}
                        className="flex min-h-56 flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 text-center text-muted-foreground transition-colors hover:border-primary hover:text-primary focus-visible:border-primary focus-visible:outline-none"
                        data-test="add-shop"
                    >
                        <span className="flex size-11 items-center justify-center rounded-md bg-primary/16 text-primary">
                            <Plus className="size-6" />
                        </span>
                        <span className="font-medium">
                            {t('backoffice.shops.add')}
                        </span>
                        <span className="text-[0.8125rem]">
                            {active.length === 0
                                ? t('backoffice.shops.add_first_hint')
                                : t('backoffice.shops.add_hint')}
                        </span>
                    </button>
                    <ShopDialog open={adding} onOpenChange={setAdding} />
                </div>

                {archived.length > 0 && (
                    <Card className="gap-0 py-0">
                        <CardHeader className="py-5">
                            <CardTitle className="text-base">
                                {t('backoffice.shops.archived')}
                            </CardTitle>
                            <CardDescription>
                                {t('backoffice.shops.archived_hint')}
                            </CardDescription>
                        </CardHeader>
                        <ul className="divide-y border-t">
                            {archived.map((shop) => (
                                <li
                                    key={shop.id}
                                    className="flex items-center gap-3 px-6 py-3 text-[0.9375rem] text-muted-foreground"
                                >
                                    <Store className="size-4 shrink-0" />
                                    <span className="text-foreground">
                                        {shop.name}
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className="font-mono"
                                    >
                                        {shop.code}
                                    </Badge>
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}
            </div>
        </>
    );
}

function ShopCard({ shop }: { shop: Shop }) {
    const { t } = useTrans();
    const liveCounters = shop.counters.filter((counter) => !counter.archived);

    return (
        <Card className="gap-0 py-0" data-test={`shop-${shop.code}`}>
            <CardContent className="space-y-5 p-6">
                <div className="flex items-start gap-3">
                    <IconTile icon={Store} />
                    <div className="min-w-0 flex-1">
                        <h2 className="truncate text-lg font-medium">
                            {shop.name}
                        </h2>
                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                            <Badge
                                variant="secondary"
                                className="font-mono"
                                title={
                                    shop.code_locked
                                        ? t('backoffice.shops.code_locked')
                                        : t('backoffice.shops.code_hint')
                                }
                            >
                                {shop.code_locked && <Lock />}
                                {shop.code}
                            </Badge>
                            <span className="flex items-center gap-1 text-[0.8125rem] text-muted-foreground">
                                <Smartphone className="size-3.5" />
                                {t('backoffice.shops.devices', {
                                    count: shop.devices,
                                })}
                            </span>
                        </div>
                    </div>
                    <div className="-mt-1 -mr-2 shrink-0">
                        <RowActions
                            label={t('backoffice.table.more_actions', {
                                name: shop.name,
                            })}
                            test={`menu-shop-${shop.code}`}
                            edit={(dialog) => (
                                <ShopDialog shop={shop} {...dialog} />
                            )}
                            archive={{
                                url: shops.archive.url(shop.id),
                                errorKey: 'shop',
                                title: t('backoffice.shops.archive_title', {
                                    name: shop.name,
                                }),
                                description: t(
                                    'backoffice.shops.archive_description',
                                ),
                                test: `archive-shop-${shop.code}`,
                            }}
                        />
                    </div>
                </div>

                <p className="flex items-start gap-2 text-[0.9375rem] text-muted-foreground">
                    <MapPin className="mt-0.5 size-4 shrink-0" />
                    {shop.address ?? t('backoffice.shops.no_address')}
                </p>

                <div className="space-y-2">
                    <div className="flex items-baseline justify-between gap-2">
                        <h3 className="text-[0.9375rem] font-medium">
                            {t('backoffice.shops.counters')}
                        </h3>
                        <span className="text-[0.8125rem] text-muted-foreground">
                            {t('backoffice.shops.counters_caption')}
                        </span>
                    </div>
                    {liveCounters.length === 0 ? (
                        <p className="rounded-md border border-dashed px-3 py-4 text-center text-[0.875rem] text-muted-foreground">
                            {t('backoffice.shops.no_counters')}
                        </p>
                    ) : (
                        <ul className="divide-y rounded-md border">
                            {liveCounters.map((counter) => (
                                <li
                                    key={counter.id}
                                    className="flex items-center gap-3 py-1.5 pr-1.5 pl-3 text-[0.9375rem]"
                                >
                                    <Monitor className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="min-w-0 flex-1 truncate">
                                        {counter.name}
                                    </span>
                                    <span className="text-[0.8125rem] whitespace-nowrap text-muted-foreground">
                                        {t('backoffice.shops.devices', {
                                            count: counter.devices,
                                        })}
                                    </span>
                                    <RowActions
                                        label={t(
                                            'backoffice.table.more_actions',
                                            { name: counter.name },
                                        )}
                                        editLabel={t(
                                            'backoffice.common.rename',
                                        )}
                                        edit={(dialog) => (
                                            <CounterDialog
                                                shopId={shop.id}
                                                counter={counter}
                                                {...dialog}
                                            />
                                        )}
                                        archive={{
                                            url: counters.archive.url(
                                                counter.id,
                                            ),
                                            errorKey: 'counter',
                                            title: t(
                                                'backoffice.shops.archive_counter_title',
                                                { name: counter.name },
                                            ),
                                            description: t(
                                                'backoffice.shops.archive_counter_description',
                                            ),
                                        }}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    <CounterDialog shopId={shop.id} />
                </div>
            </CardContent>
        </Card>
    );
}

function ShopDialog({
    shop,
    open: shown,
    onOpenChange,
}: {
    shop?: Shop;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useDialogState(shown, onOpenChange);
    const form = useForm({
        name: shop?.name ?? '',
        code: shop?.code ?? '',
        address: shop?.address ?? '',
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);

                if (!shop) {
                    form.reset();
                }
            },
        };

        if (shop) {
            form.put(shops.update.url(shop.id), options);
        } else {
            form.post(shops.store.url(), options);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.clearErrors();
            }}
        >
            {shown === undefined && (
                <DialogTrigger asChild>
                    {shop ? (
                        <Button variant="ghost" size="sm">
                            <SquarePen />
                            {t('backoffice.common.edit')}
                        </Button>
                    ) : (
                        <Button data-test="add-shop">
                            <Plus />
                            {t('backoffice.shops.add')}
                        </Button>
                    )}
                </DialogTrigger>
            )}
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {shop
                                ? t('backoffice.shops.edit_title')
                                : t('backoffice.shops.add')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.shops.code_hint')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="shop-name">
                            {t('backoffice.shops.name')}
                        </Label>
                        <Input
                            icon={Store}
                            id="shop-name"
                            required
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="shop-code">
                            {t('backoffice.shops.code')}
                        </Label>
                        <Input
                            icon={Hash}
                            id="shop-code"
                            required
                            maxLength={8}
                            className="w-40 font-mono"
                            disabled={shop?.code_locked}
                            value={form.data.code}
                            onChange={(e) =>
                                form.setData(
                                    'code',
                                    e.target.value.toUpperCase(),
                                )
                            }
                        />
                        {shop?.code_locked && (
                            <p className="text-sm text-muted-foreground">
                                {t('backoffice.shops.code_locked')}
                            </p>
                        )}
                        <InputError message={form.errors.code} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="shop-address">
                            {t('backoffice.shops.address')}
                        </Label>
                        <Input
                            icon={MapPin}
                            id="shop-address"
                            value={form.data.address}
                            onChange={(e) =>
                                form.setData('address', e.target.value)
                            }
                        />
                        <InputError message={form.errors.address} />
                    </div>

                    {/* The plan's shop limit (ADR 0016). */}
                    <InputError
                        message={
                            (form.errors as Record<string, string | undefined>)
                                .limit
                        }
                    />

                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('backoffice.common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CounterDialog({
    shopId,
    counter,
    open: shown,
    onOpenChange,
}: {
    shopId: string;
    counter?: CounterRow;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useDialogState(shown, onOpenChange);
    const form = useForm({ name: counter?.name ?? '' });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);

                if (!counter) {
                    form.reset();
                }
            },
        };

        if (counter) {
            form.put(counters.update.url(counter.id), options);
        } else {
            form.post(counters.store.url(shopId), options);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.clearErrors();
            }}
        >
            {shown === undefined && (
                <DialogTrigger asChild>
                    {counter ? (
                        <Button variant="ghost" size="sm">
                            {t('backoffice.common.rename')}
                        </Button>
                    ) : (
                        <Button variant="outline" size="sm">
                            <Plus />
                            {t('backoffice.shops.add_counter')}
                        </Button>
                    )}
                </DialogTrigger>
            )}
            <DialogContent>
                <form onSubmit={submit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>
                            {counter
                                ? t('backoffice.shops.rename_counter')
                                : t('backoffice.shops.add_counter')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('backoffice.shops.counter_hint')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`counter-${counter?.id ?? shopId}`}>
                            {t('backoffice.shops.counter_name')}
                        </Label>
                        <Input
                            icon={Monitor}
                            id={`counter-${counter?.id ?? shopId}`}
                            required
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('backoffice.common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Shops.layout = {
    breadcrumbs: [{ title: 'backoffice.shops.title', href: index() }],
};
