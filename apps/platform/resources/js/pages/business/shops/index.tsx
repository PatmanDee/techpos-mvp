import { Head, useForm } from '@inertiajs/react';
import {
    Hash,
    Lock,
    MapPin,
    Monitor,
    SquarePen,
    Plus,
    Store,
} from 'lucide-react';
import type { FormEvent } from 'react';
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

export default function Shops({ shops: list }: { shops: Shop[] }) {
    const { t } = useTrans();
    const active = list.filter((shop) => !shop.archived);
    const archived = list.filter((shop) => shop.archived);

    return (
        <>
            <Head title={t('backoffice.shops.title')} />

            <div className="space-y-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={t('backoffice.shops.title')}
                        description={t('backoffice.shops.description')}
                    />
                    <ShopDialog />
                </div>

                {active.map((shop) => (
                    <ShopCard key={shop.id} shop={shop} />
                ))}

                {archived.length > 0 && (
                    <div className="space-y-2">
                        <h3 className="text-sm font-medium text-muted-foreground">
                            {t('backoffice.shops.archived')}
                        </h3>
                        <ul className="space-y-1 text-sm text-muted-foreground">
                            {archived.map((shop) => (
                                <li key={shop.id}>
                                    {shop.name} ({shop.code})
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </>
    );
}

function ShopCard({ shop }: { shop: Shop }) {
    const { t } = useTrans();
    const liveCounters = shop.counters.filter((counter) => !counter.archived);

    return (
        <Card data-test={`shop-${shop.code}`}>
            <CardHeader className="flex flex-row items-start justify-between gap-4">
                <div className="space-y-1">
                    <CardTitle className="flex items-center gap-2">
                        {shop.name}
                        <Badge variant="outline" className="font-mono">
                            {shop.code_locked && <Lock />}
                            {shop.code}
                        </Badge>
                    </CardTitle>
                    <CardDescription>
                        {shop.address ?? t('backoffice.shops.no_address')}
                        {' · '}
                        {t('backoffice.shops.devices', {
                            count: shop.devices,
                        })}
                    </CardDescription>
                </div>
                <RowActions
                    label={t('backoffice.table.more_actions', {
                        name: shop.name,
                    })}
                    test={`menu-shop-${shop.code}`}
                    edit={(dialog) => <ShopDialog shop={shop} {...dialog} />}
                    archive={{
                        url: shops.archive.url(shop.id),
                        errorKey: 'shop',
                        title: t('backoffice.shops.archive_title', {
                            name: shop.name,
                        }),
                        description: t('backoffice.shops.archive_description'),
                        test: `archive-shop-${shop.code}`,
                    }}
                />
            </CardHeader>
            <CardContent className="space-y-3">
                <h4 className="text-sm font-medium">
                    {t('backoffice.shops.counters')}
                </h4>
                <ul className="divide-y rounded-md border">
                    {liveCounters.map((counter) => (
                        <li
                            key={counter.id}
                            className="flex items-center justify-between gap-2 px-3 py-2 text-sm"
                        >
                            <span>
                                {counter.name}
                                {counter.devices > 0 && (
                                    <span className="ml-2 text-muted-foreground">
                                        {t('backoffice.shops.devices', {
                                            count: counter.devices,
                                        })}
                                    </span>
                                )}
                            </span>
                            <RowActions
                                label={t('backoffice.table.more_actions', {
                                    name: counter.name,
                                })}
                                editLabel={t('backoffice.common.rename')}
                                edit={(dialog) => (
                                    <CounterDialog
                                        shopId={shop.id}
                                        counter={counter}
                                        {...dialog}
                                    />
                                )}
                                archive={{
                                    url: counters.archive.url(counter.id),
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
                <CounterDialog shopId={shop.id} />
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
