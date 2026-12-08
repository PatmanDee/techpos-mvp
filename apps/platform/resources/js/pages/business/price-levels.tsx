import { Head } from '@inertiajs/react';
import { Archive, Plus, SquarePen } from 'lucide-react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { InitialsTile, RowMenu } from '@/components/data-table';
import Heading from '@/components/heading';
import { NameDialog } from '@/components/named-list';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import levelRoutes, { index } from '@/routes/business/price-levels';

type Level = {
    id: string;
    key: string | null;
    name: string;
    archived: boolean;
    /** Active products with a business-wide price on this level. */
    products: number;
};

/**
 * PRD-09, ADR 0017, ADR 0024: Retail, Wholesale and custom price levels, a
 * card each like Sneat's role cards: what the level is for, how many
 * products have a price on it, and rename or archive. Retail is the price
 * when no other applies and cannot be archived.
 */
export default function PriceLevels({
    levels,
    products,
}: {
    levels: Level[];
    products: number;
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.price_levels.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.price_levels.title')}
                    description={t('backoffice.price_levels.description')}
                />

                <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                    {levels.map((level) => (
                        <LevelCard
                            key={level.id}
                            level={level}
                            total={products}
                        />
                    ))}

                    <NameDialog
                        url={levelRoutes.store.url()}
                        title={t('backoffice.price_levels.add')}
                        label={t('backoffice.price_levels.name')}
                        trigger={
                            <button
                                type="button"
                                className="flex min-h-48 flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 text-center text-muted-foreground transition-colors hover:border-primary hover:text-primary focus-visible:border-primary focus-visible:outline-none"
                                data-test="add-level"
                            >
                                <span className="flex size-11 items-center justify-center rounded-md bg-primary/16 text-primary">
                                    <Plus className="size-6" />
                                </span>
                                <span className="font-medium">
                                    {t('backoffice.price_levels.add')}
                                </span>
                                <span className="text-[0.8125rem]">
                                    {t('backoffice.price_levels.add_hint')}
                                </span>
                            </button>
                        }
                    />
                </div>
            </div>
        </>
    );
}

function LevelCard({ level, total }: { level: Level; total: number }) {
    const { t } = useTrans();
    const [asking, setAsking] = useState(false);
    const retail = level.key === 'retail';
    const share = total === 0 ? 0 : Math.round((level.products / total) * 100);

    return (
        <Card
            className={cn('gap-0 py-0', level.archived && 'opacity-70')}
            data-test={`level-${level.key ?? level.name}`}
        >
            <CardContent className="flex h-full flex-col gap-5 p-6">
                <div className="flex items-start gap-3">
                    <InitialsTile id={level.id} name={level.name} />
                    <div className="min-w-0 flex-1">
                        <h2 className="truncate text-lg font-medium">
                            {level.name}
                        </h2>
                        <div className="mt-1 flex flex-wrap gap-1.5">
                            {retail && (
                                <Badge>
                                    {t('backoffice.price_levels.default')}
                                </Badge>
                            )}
                            {level.key !== null && (
                                <Badge variant="secondary">
                                    {t('backoffice.price_levels.built_in')}
                                </Badge>
                            )}
                            {level.archived && (
                                <Badge variant="secondary">
                                    {t('backoffice.price_levels.archived')}
                                </Badge>
                            )}
                        </div>
                    </div>
                    {!level.archived && (
                        <div className="-mt-1 -mr-2 flex shrink-0">
                            <NameDialog
                                url={levelRoutes.update.url(level.id)}
                                method="put"
                                initial={level.name}
                                title={t('backoffice.price_levels.edit_title')}
                                label={t('backoffice.price_levels.name')}
                                trigger={
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-9"
                                        aria-label={t(
                                            'backoffice.price_levels.rename',
                                            { name: level.name },
                                        )}
                                    >
                                        <SquarePen className="size-[1.125rem]" />
                                    </Button>
                                }
                            />
                            {!retail && (
                                <RowMenu
                                    label={t('backoffice.table.more_actions', {
                                        name: level.name,
                                    })}
                                    test={`menu-${level.key ?? level.name}`}
                                >
                                    <DropdownMenuItem
                                        variant="destructive"
                                        onSelect={() => setAsking(true)}
                                    >
                                        <Archive />
                                        {t('backoffice.common.archive')}
                                    </DropdownMenuItem>
                                </RowMenu>
                            )}
                        </div>
                    )}
                </div>

                <p className="flex-1 text-[0.9375rem] text-muted-foreground">
                    {retail
                        ? t('backoffice.price_levels.retail_use')
                        : t('backoffice.price_levels.other_use')}
                </p>

                <div className="space-y-2">
                    <div className="flex items-baseline justify-between gap-2 text-[0.9375rem]">
                        <span>
                            {t('backoffice.price_levels.priced', {
                                count: level.products,
                                total,
                            })}
                        </span>
                        <span className="text-muted-foreground tabular-nums">
                            {share}%
                        </span>
                    </div>
                    <div
                        className="h-2 overflow-hidden rounded-full bg-primary/16"
                        role="progressbar"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={share}
                        aria-label={level.name}
                    >
                        <div
                            className="h-full rounded-full bg-primary"
                            style={{ width: `${share}%` }}
                        />
                    </div>
                    {!retail && !level.archived && level.products < total && (
                        <p className="text-[0.8125rem] text-muted-foreground">
                            {t('backoffice.price_levels.falls_back')}
                        </p>
                    )}
                </div>
            </CardContent>

            {!retail && (
                <ConfirmAction
                    url={levelRoutes.archive.url(level.id)}
                    open={asking}
                    onOpenChange={setAsking}
                    errorKey="level"
                    title={t('backoffice.price_levels.archive_title', {
                        name: level.name,
                    })}
                    description={t(
                        'backoffice.price_levels.archive_description',
                    )}
                    confirmLabel={t('backoffice.common.archive')}
                />
            )}
        </Card>
    );
}

PriceLevels.layout = {
    breadcrumbs: [{ title: 'backoffice.price_levels.title', href: index() }],
};
