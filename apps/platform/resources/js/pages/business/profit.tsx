import { Head, Link, router } from '@inertiajs/react';
import { Info, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { useListHref } from '@/components/data-table';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { DatePicker } from '@/components/ui/date-picker';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { profit as profitPage } from '@/routes/business';
import { edit as editProduct } from '@/routes/business/products';

/** What is added, then each line taken off, in the order of the formula. */
const LINES = [
    { key: 'sales', sign: 1, hint: true },
    { key: 'refunds', sign: -1, hint: true },
    { key: 'left_out', sign: -1, hint: true },
    { key: 'cost_of_goods', sign: -1, hint: true },
    { key: 'fees', sign: -1, hint: false },
    { key: 'expenses', sign: -1, hint: false },
    { key: 'stock_losses', sign: -1, hint: true },
] as const;

type Figures = Record<(typeof LINES)[number]['key'] | 'profit', string>;

type Filters = { store: string | null; from: string; to: string };

type Props = {
    currency: string;
    figures: Figures;
    covered_percent: number | null;
    own_use: string;
    whole_business: string | null;
    uncosted_items: {
        name: string;
        product_id: string | null;
        amount: string;
    }[];
    uncosted_count: number;
    uncosted_losses: { name: string; quantity: string }[];
    uncosted_losses_count: number;
    waiting_tills: {
        name: string;
        shop: string;
        last_sync_at: string | null;
    }[];
    unreadable: number;
    filters: Filters;
    presets: { key: string; from: string; to: string }[];
    stores: { id: string; name: string }[];
};

const ALL = 'all';

const isZero = (amount: string): boolean => /^-?0(\.0+)?$/.test(amount);

/** The amount as it counts in the sum: "-5.00" for a cost of 5.00. */
const asCounted = (amount: string, sign: 1 | -1): string => {
    if (sign === 1 || isZero(amount)) {
        return amount;
    }

    return amount.startsWith('-') ? `+${amount.slice(1)}` : `-${amount}`;
};

/**
 * EXP-03, ADR 0035, ADR 0024: simple profit for a period, for one shop or
 * all. The server does every sum; the page shows how it adds up and says
 * plainly what it leaves out and what may still change.
 */
export default function Profit({
    currency,
    figures,
    covered_percent: covered,
    own_use: ownUse,
    whole_business: wholeBusiness,
    uncosted_items: items,
    uncosted_count: itemCount,
    uncosted_losses: losses,
    uncosted_losses_count: lossCount,
    waiting_tills: waiting,
    unreadable,
    filters,
    presets,
    stores,
}: Props) {
    const { t } = useTrans();
    const { can } = usePermissions();
    const listHref = useListHref();
    const loss = figures.profit.startsWith('-');

    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref({ ...filters, ...changes }),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    return (
        <>
            <Head title={t('backoffice.profit.title')} />

            <div className="space-y-6">
                <div className="space-y-1">
                    <Heading
                        title={t('backoffice.profit.title')}
                        description={t('backoffice.profit.description')}
                    />
                    <Hint>{t('backoffice.profit.hint', { currency })}</Hint>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.profit.filters.title')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="flex flex-wrap gap-2">
                            {presets.map((preset) => {
                                const chosen =
                                    preset.from === filters.from &&
                                    preset.to === filters.to;

                                return (
                                    <Button
                                        key={preset.key}
                                        size="sm"
                                        variant={chosen ? 'default' : 'outline'}
                                        aria-pressed={chosen}
                                        onClick={() =>
                                            go({
                                                from: preset.from,
                                                to: preset.to,
                                            })
                                        }
                                        data-test={`preset-${preset.key}`}
                                    >
                                        {t(
                                            `backoffice.profit.presets.${preset.key}`,
                                        )}
                                    </Button>
                                );
                            })}
                        </div>
                        <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {stores.length > 1 && (
                                <div className="grid gap-2">
                                    <Label htmlFor="profit-shop">
                                        {t('backoffice.profit.filters.shop')}
                                    </Label>
                                    <Select
                                        value={filters.store ?? ALL}
                                        onValueChange={(next) =>
                                            go({
                                                store:
                                                    next === ALL ? null : next,
                                            })
                                        }
                                    >
                                        <SelectTrigger
                                            id="profit-shop"
                                            className="w-full"
                                            data-test="filter-store"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={ALL}>
                                                {t(
                                                    'backoffice.profit.filters.all_shops',
                                                )}
                                            </SelectItem>
                                            {stores.map((store) => (
                                                <SelectItem
                                                    key={store.id}
                                                    value={store.id}
                                                >
                                                    {store.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="profit-from">
                                    {t('backoffice.profit.filters.from')}
                                </Label>
                                <DatePicker
                                    id="profit-from"
                                    clearable={false}
                                    value={filters.from}
                                    max={filters.to}
                                    onChange={(day) =>
                                        day !== null && go({ from: day })
                                    }
                                    test="filter-from"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="profit-to">
                                    {t('backoffice.profit.filters.to')}
                                </Label>
                                <DatePicker
                                    id="profit-to"
                                    clearable={false}
                                    value={filters.to}
                                    min={filters.from}
                                    onChange={(day) =>
                                        day !== null && go({ to: day })
                                    }
                                    test="filter-to"
                                />
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {waiting.length > 0 && (
                    <Note
                        warning
                        title={t('backoffice.profit.waiting_title', {
                            count: waiting.length,
                        })}
                        test="waiting-tills"
                    >
                        <p>{t('backoffice.profit.waiting_body')}</p>
                        <ul className="mt-1">
                            {waiting.map((till, index) => (
                                <li key={index}>
                                    {till.last_sync_at === null
                                        ? t('backoffice.profit.waiting_never', {
                                              till: till.name,
                                              shop: till.shop,
                                          })
                                        : t('backoffice.profit.waiting_till', {
                                              till: till.name,
                                              shop: till.shop,
                                              at: till.last_sync_at,
                                          })}
                                </li>
                            ))}
                        </ul>
                    </Note>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.profit.statement')}
                        </CardTitle>
                        <CardDescription data-test="profit-covered">
                            {covered === null
                                ? t('backoffice.profit.covered_none')
                                : t('backoffice.profit.covered', {
                                      percent: covered,
                                  })}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <dl className="max-w-2xl divide-y divide-border">
                            {LINES.filter(
                                ({ key }) =>
                                    key !== 'left_out' || !isZero(figures[key]),
                            ).map(({ key, sign, hint }) => (
                                <div
                                    key={key}
                                    className="flex items-start justify-between gap-4 py-3"
                                >
                                    <dt>
                                        {t(`backoffice.profit.lines.${key}`)}
                                        {hint && (
                                            <span className="block text-[0.8125rem] text-muted-foreground">
                                                {t(
                                                    `backoffice.profit.line_hints.${key}`,
                                                )}
                                            </span>
                                        )}
                                    </dt>
                                    <dd
                                        className="whitespace-nowrap tabular-nums"
                                        data-test={`profit-${key}`}
                                    >
                                        {asCounted(figures[key], sign)}
                                    </dd>
                                </div>
                            ))}
                            <div className="flex items-baseline justify-between gap-4 py-4 text-lg font-medium">
                                <dt>
                                    {t(
                                        loss
                                            ? 'backoffice.profit.lines.loss'
                                            : 'backoffice.profit.lines.profit',
                                    )}
                                </dt>
                                <dd
                                    className={cn(
                                        'whitespace-nowrap tabular-nums',
                                        loss && 'text-destructive',
                                    )}
                                    data-test="profit-profit"
                                >
                                    {currency} {figures.profit}
                                </dd>
                            </div>
                        </dl>

                        <div className="space-y-1">
                            {!isZero(ownUse) && (
                                <Hint>
                                    {t('backoffice.profit.own_use', {
                                        amount: `${currency} ${ownUse}`,
                                    })}
                                </Hint>
                            )}
                            {wholeBusiness !== null &&
                                !isZero(wholeBusiness) && (
                                    <Hint>
                                        {t('backoffice.profit.whole_business', {
                                            amount: `${currency} ${wholeBusiness}`,
                                        })}
                                    </Hint>
                                )}
                        </div>
                    </CardContent>
                </Card>

                {unreadable > 0 && (
                    <Note
                        warning
                        title={t('backoffice.profit.unreadable', {
                            count: unreadable,
                        })}
                        test="unreadable"
                    />
                )}

                {itemCount > 0 && (
                    <NamesCard
                        title={t('backoffice.profit.items_title')}
                        body={t('backoffice.profit.items_body')}
                        columns={[
                            t('backoffice.profit.item'),
                            t('backoffice.profit.amount'),
                        ]}
                        more={itemCount - items.length}
                        rows={items.map((item) => [
                            item.product_id !== null &&
                            can('catalogue.manage') ? (
                                <Link
                                    href={editProduct(item.product_id)}
                                    className="font-medium text-primary hover:underline"
                                >
                                    {item.name}
                                </Link>
                            ) : (
                                item.name
                            ),
                            `${currency} ${item.amount}`,
                        ])}
                        test="uncosted-items"
                    />
                )}

                {lossCount > 0 && (
                    <NamesCard
                        title={t('backoffice.profit.losses_title')}
                        body={t('backoffice.profit.losses_body')}
                        columns={[
                            t('backoffice.profit.item'),
                            t('backoffice.profit.quantity'),
                        ]}
                        more={lossCount - losses.length}
                        rows={losses.map((line) => [line.name, line.quantity])}
                        test="uncosted-losses"
                    />
                )}
            </div>
        </>
    );
}

/** Something about the figures the reader must know before trusting them. */
function Note({
    title,
    warning = false,
    children,
    test,
}: {
    title: string;
    warning?: boolean;
    children?: ReactNode;
    test: string;
}) {
    const Icon = warning ? TriangleAlert : Info;

    return (
        <div
            className={cn(
                'flex items-start gap-3 rounded-md border px-4 py-3 text-[0.9375rem]',
                warning && 'border-warning/40 bg-warning/10',
            )}
            data-test={test}
        >
            <Icon
                aria-hidden="true"
                className={cn(
                    'mt-0.5 size-4 shrink-0',
                    warning && 'text-warning',
                )}
            />
            <div className="min-w-0">
                <p className="font-medium">{title}</p>
                {children}
            </div>
        </div>
    );
}

/** A short two-column list of names with a figure each. */
function NamesCard({
    title,
    body,
    columns,
    rows,
    more,
    test,
}: {
    title: string;
    body: string;
    columns: [string, string];
    rows: [ReactNode, string][];
    more: number;
    test: string;
}) {
    const { t } = useTrans();

    return (
        <Card data-test={test}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{body}</CardDescription>
            </CardHeader>
            <CardContent>
                <table className="w-full max-w-2xl text-left">
                    <thead className="text-[0.8125rem] text-muted-foreground">
                        <tr>
                            <th scope="col" className="pb-2 font-medium">
                                {columns[0]}
                            </th>
                            <th
                                scope="col"
                                className="pb-2 text-right font-medium"
                            >
                                {columns[1]}
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                        {rows.map(([name, figure], index) => (
                            <tr key={index}>
                                <td className="py-2 pr-4 break-words">
                                    {name}
                                </td>
                                <td className="py-2 text-right whitespace-nowrap tabular-nums">
                                    {figure}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {more > 0 && (
                    <p className="pt-3 text-[0.8125rem] text-muted-foreground">
                        {t('backoffice.profit.more', { count: more })}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

Profit.layout = {
    breadcrumbs: [{ title: 'backoffice.profit.title', href: profitPage() }],
};
