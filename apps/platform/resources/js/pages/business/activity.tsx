import { Head, router } from '@inertiajs/react';
import {
    Building2,
    Coins,
    FileText,
    History,
    Package,
    Smartphone,
    Store,
    Users,
} from 'lucide-react';
import type { ComponentType } from 'react';
import {
    DataTable,
    EmptyRow,
    IconTile,
    TableBody,
    TableFooter,
    TableHead,
    TableRow,
    Td,
    Th,
    useListHref,
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { UserAvatar } from '@/components/user-avatar';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { activity } from '@/routes/business';

type Entry = {
    id: string;
    at: string;
    /** Null when Techpos itself did it (sign-up, a scheduled job). */
    actor: string | null;
    /** The till it came from, if any. */
    via: string | null;
    area: string | null;
    summary: string;
};

type Filters = {
    person: string | null;
    area: string | null;
    from: string | null;
    to: string | null;
};

const ALL = 'all';

const AREA_ICONS: Record<string, ComponentType<{ className?: string }>> = {
    products: Package,
    staff: Users,
    shops: Store,
    money: Coins,
    business: Building2,
};

const AREA_TONES: Record<string, string> = {
    products: 'bg-primary/16 text-primary',
    staff: 'bg-info/16 text-info',
    shops: 'bg-success/16 text-success',
    money: 'bg-warning/16 text-warning',
    business: 'bg-secondary text-secondary-foreground',
};

/**
 * LPV-03, ADR 0024: the activity record, who did what and when, newest
 * first. Owners see it, and anyone whose role has "View activity". Filter
 * by person, area and dates; entries are kept for good and never change.
 */
export default function Activity({
    entries,
    pagination,
    filters,
    people,
    areas,
}: {
    entries: Entry[];
    pagination: Pagination;
    filters: Filters;
    people: { id: string; name: string }[];
    areas: string[];
}) {
    const { t } = useTrans();
    const listHref = useListHref();
    const pageHref = usePageHref();
    const filtered = Object.values(filters).some((value) => value !== null);

    // A filter change starts again from page 1, keeping the page size.
    const go = (changes: Partial<Filters>): void =>
        router.get(
            listHref(changes),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    return (
        <>
            <Head title={t('backoffice.activity.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.activity.title')}
                    description={t('backoffice.activity.description')}
                />

                <Card className="gap-0 py-0">
                    <div className="space-y-4 p-6">
                        <h2 className="text-lg font-medium">
                            {t('backoffice.activity.filters')}
                        </h2>
                        <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_10rem_10rem_auto]">
                            <div className="grid gap-2">
                                <Label htmlFor="activity-person">
                                    {t('backoffice.activity.person')}
                                </Label>
                                <Select
                                    value={filters.person ?? ALL}
                                    onValueChange={(value) =>
                                        go({
                                            person:
                                                value === ALL ? null : value,
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        id="activity-person"
                                        className="w-full"
                                        data-test="filter-person"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t('backoffice.activity.everyone')}
                                        </SelectItem>
                                        {people.map((person) => (
                                            <SelectItem
                                                key={person.id}
                                                value={person.id}
                                            >
                                                {person.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="activity-area">
                                    {t('backoffice.activity.area')}
                                </Label>
                                <Select
                                    value={filters.area ?? ALL}
                                    onValueChange={(value) =>
                                        go({
                                            area: value === ALL ? null : value,
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        id="activity-area"
                                        className="w-full"
                                        data-test="filter-area"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t('backoffice.activity.all_areas')}
                                        </SelectItem>
                                        {areas.map((area) => (
                                            <SelectItem key={area} value={area}>
                                                {t(
                                                    `backoffice.activity.areas.${area}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="activity-from">
                                    {t('backoffice.activity.from')}
                                </Label>
                                <Input
                                    id="activity-from"
                                    type="date"
                                    value={filters.from ?? ''}
                                    max={filters.to ?? undefined}
                                    onChange={(event) =>
                                        go({ from: event.target.value || null })
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="activity-to">
                                    {t('backoffice.activity.to')}
                                </Label>
                                <Input
                                    id="activity-to"
                                    type="date"
                                    value={filters.to ?? ''}
                                    min={filters.from ?? undefined}
                                    onChange={(event) =>
                                        go({ to: event.target.value || null })
                                    }
                                />
                            </div>
                            {filtered && (
                                <Button
                                    variant="ghost"
                                    onClick={() =>
                                        go({
                                            person: null,
                                            area: null,
                                            from: null,
                                            to: null,
                                        })
                                    }
                                >
                                    {t('backoffice.activity.clear')}
                                </Button>
                            )}
                        </div>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.activity.columns.what')}
                            </Th>
                            <Th>{t('backoffice.activity.columns.who')}</Th>
                            <Th last className="text-right">
                                {t('backoffice.activity.columns.when')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {entries.length === 0 && (
                                <EmptyRow columns={3}>
                                    {filtered
                                        ? t('backoffice.activity.none_found')
                                        : t('backoffice.activity.none')}
                                </EmptyRow>
                            )}
                            {entries.map((entry) => (
                                <TableRow
                                    key={entry.id}
                                    data-test="activity-row"
                                >
                                    <Td first>
                                        <div className="flex items-center gap-3">
                                            <IconTile
                                                icon={
                                                    (entry.area &&
                                                        AREA_ICONS[
                                                            entry.area
                                                        ]) ||
                                                    FileText
                                                }
                                                tone={
                                                    (entry.area &&
                                                        AREA_TONES[
                                                            entry.area
                                                        ]) ||
                                                    'bg-secondary text-secondary-foreground'
                                                }
                                            />
                                            <div className="min-w-0">
                                                <div>{entry.summary}</div>
                                                {entry.area && (
                                                    <div className="text-[0.8125rem] text-muted-foreground">
                                                        {t(
                                                            `backoffice.activity.areas.${entry.area}`,
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        {entry.actor ? (
                                            <div className="flex items-center gap-2.5">
                                                <UserAvatar
                                                    user={{
                                                        id: entry.actor,
                                                        name: entry.actor,
                                                    }}
                                                />
                                                <div className="min-w-0">
                                                    <div className="whitespace-nowrap">
                                                        {entry.actor}
                                                    </div>
                                                    {entry.via && (
                                                        <div className="flex items-center gap-1 text-[0.8125rem] text-muted-foreground">
                                                            <Smartphone className="size-3.5" />
                                                            {t(
                                                                'backoffice.activity.on_till',
                                                                {
                                                                    till: entry.via,
                                                                },
                                                            )}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        ) : (
                                            <span className="flex items-center gap-2 text-muted-foreground">
                                                <History className="size-4" />
                                                {t(
                                                    'backoffice.activity.system',
                                                )}
                                            </span>
                                        )}
                                    </Td>
                                    <Td
                                        last
                                        className="text-right whitespace-nowrap text-muted-foreground"
                                    >
                                        <time dateTime={entry.at}>
                                            {formatMoment(entry.at)}
                                        </time>
                                    </Td>
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>
                    <TableFooter
                        pagination={pagination}
                        href={pageHref}
                        sizes
                    />
                </Card>
            </div>
        </>
    );
}

Activity.layout = {
    breadcrumbs: [{ title: 'backoffice.activity.title', href: activity() }],
};
