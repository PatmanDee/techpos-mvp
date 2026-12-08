import { Head, Link, useForm } from '@inertiajs/react';
import { FolderTree, Package, Ruler, Store, Tag } from 'lucide-react';
import type { FormEvent } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import catalogue, { index } from '@/routes/admin/catalogue';
import { show as client } from '@/routes/admin/clients';

/** Field icons (vertical form with icons). */
const CATALOGUE_FIELD_ICONS = {
    name: Package,
    brand: Tag,
    size: Ruler,
    category_name: FolderTree,
} as const;

type Entry = {
    name: string;
    brand: string | null;
    size: string | null;
    category_name: string | null;
    status: 'published' | 'rejected';
    source: 'operator' | 'agreement';
    reviewed_at: string | null;
    prefill: string;
};

type Suggestion = {
    business: { id: string; name: string };
    name: string;
    category_name: string | null;
    updated_at: string;
};

type Props = {
    barcode: string;
    entry: Entry | null;
    suggestions: Suggestion[];
    names: { name: string; businesses: number }[];
    suggestedName: string | null;
};

/**
 * MIG-01, ADR 0023, ADR 0024: one barcode in the shared catalogue. Edit and publish
 * its entry, or reject it so businesses agreeing never publish it; see each
 * business's suggestion. Businesses never see who else suggested it.
 */
export default function CatalogueEntry({
    barcode,
    entry,
    suggestions,
    names,
    suggestedName,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        name: entry?.name || suggestedName || '',
        brand: entry?.brand ?? '',
        size: entry?.size ?? '',
        category_name:
            entry?.category_name ?? suggestions[0]?.category_name ?? '',
    });

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        form.put(catalogue.update.url(barcode), { preserveScroll: true });
    };

    const field = (
        key: 'name' | 'brand' | 'size' | 'category_name',
        max: number,
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={key}>{t(`admin.catalogue.fields.${key}`)}</Label>
            <Input
                icon={CATALOGUE_FIELD_ICONS[key]}
                id={key}
                maxLength={max}
                required={key === 'name'}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
            />
            <InputError message={form.errors[key]} />
        </div>
    );

    return (
        <>
            <Head title={barcode} />

            <div className="w-full max-w-4xl space-y-6 px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-x-4">
                    <Heading
                        title={barcode}
                        description={
                            entry
                                ? t('admin.catalogue.show.prefills', {
                                      name: entry.prefill,
                                  })
                                : t('admin.catalogue.show.no_entry')
                        }
                    />
                    {entry && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <Badge
                                variant={
                                    entry.status === 'published'
                                        ? 'default'
                                        : 'secondary'
                                }
                            >
                                {t(`admin.catalogue.status.${entry.status}`)}
                            </Badge>
                            <span className="text-muted-foreground">
                                {t(`admin.catalogue.source.${entry.source}`)}
                                {entry.reviewed_at &&
                                    ` · ${t('admin.catalogue.show.reviewed', {
                                        when: formatMoment(entry.reviewed_at),
                                    })}`}
                            </span>
                        </div>
                    )}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('admin.catalogue.show.entry')}</CardTitle>
                        <CardDescription>
                            {t('admin.catalogue.show.entry_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="space-y-4">
                            <Hint>{t('admin.catalogue.show.status_hint')}</Hint>
                            <div className="grid gap-4 sm:grid-cols-2">
                                {field('name', 128)}
                                {field('brand', 64)}
                                {field('size', 32)}
                                {field('category_name', 64)}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                    data-test="catalogue-publish"
                                >
                                    {form.processing && <Spinner />}
                                    {t('admin.catalogue.show.publish')}
                                </Button>
                                {entry?.status !== 'rejected' && (
                                    <ConfirmAction
                                        url={catalogue.reject.url(barcode)}
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                data-test="catalogue-reject"
                                            >
                                                {t(
                                                    'admin.catalogue.show.reject',
                                                )}
                                            </Button>
                                        }
                                        title={t(
                                            'admin.catalogue.show.reject_title',
                                            { barcode },
                                        )}
                                        description={t(
                                            'admin.catalogue.show.reject_description',
                                        )}
                                        confirmLabel={t(
                                            'admin.catalogue.show.reject',
                                        )}
                                        errorKey="barcode"
                                    />
                                )}
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('admin.catalogue.show.suggestions', {
                                count: suggestions.length,
                            })}
                        </CardTitle>
                        {names.length > 1 && (
                            <CardDescription>
                                {t('admin.catalogue.show.names', {
                                    names: names
                                        .map(
                                            (name) =>
                                                `${name.name} (${name.businesses})`,
                                        )
                                        .join(', '),
                                })}
                            </CardDescription>
                        )}
                    </CardHeader>
                    <CardContent className="space-y-3">
                        <Hint>{t('admin.catalogue.show.privacy')}</Hint>
                        {suggestions.length === 0 ? (
                            <EmptyState
                                icon={Store}
                                className="py-6"
                                title={t(
                                    'admin.catalogue.show.no_suggestions_title',
                                )}
                                description={t(
                                    'admin.catalogue.show.no_suggestions',
                                )}
                            />
                        ) : (
                            <ul className="divide-y text-sm">
                                {suggestions.map((suggestion) => (
                                    <li
                                        key={suggestion.business.id}
                                        className="grid gap-x-4 gap-y-1 py-2 sm:grid-cols-[minmax(10rem,1fr)_minmax(12rem,2fr)_8rem]"
                                    >
                                        <Link
                                            href={client(
                                                suggestion.business.id,
                                            )}
                                            className="font-medium underline-offset-4 hover:underline"
                                        >
                                            {suggestion.business.name}
                                        </Link>
                                        <span>
                                            {suggestion.name}
                                            {suggestion.category_name && (
                                                <span className="text-muted-foreground">
                                                    {' · '}
                                                    {suggestion.category_name}
                                                </span>
                                            )}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {formatMoment(
                                                suggestion.updated_at,
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

CatalogueEntry.layout = {
    breadcrumbs: [{ title: 'admin.catalogue.title', href: index() }],
};
