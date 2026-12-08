import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { SimplePager, type SimplePagination } from '@/components/simple-pager';
import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';
import catalogue, { index } from '@/routes/admin/catalogue';

type Suggestion = {
    barcode: string;
    businesses: number;
    names: { name: string; businesses: number }[];
};

type Props = {
    suggestions: Suggestion[];
    pagination: SimplePagination;
    agreement: number;
};

/**
 * MIG-01, ADR 0023: barcodes businesses suggested that have no entry yet,
 * most businesses first, with the names they gave. Names that differ wait
 * here for an operator; open a barcode to publish or reject it.
 */
export default function CatalogueSuggestions({
    suggestions,
    pagination,
    agreement,
}: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('admin.catalogue.suggestions.title')} />

            <div className="w-full max-w-6xl space-y-6 px-4 py-6">
                <Heading
                    variant="small"
                    title={t('admin.catalogue.suggestions.title')}
                    description={t('admin.catalogue.suggestions.description', {
                        count: agreement,
                    })}
                />

                {suggestions.length === 0 ? (
                    <p className="rounded-md border border-dashed p-6 text-sm text-muted-foreground">
                        {t('admin.catalogue.suggestions.none')}
                    </p>
                ) : (
                    <div className="divide-y rounded-md border">
                        {suggestions.map((suggestion) => (
                            <Link
                                key={suggestion.barcode}
                                href={catalogue.show(suggestion.barcode)}
                                className="grid gap-x-6 gap-y-1 px-4 py-3 text-sm hover:bg-muted/50 md:grid-cols-[10rem_8rem_1fr]"
                                data-test="suggestion-row"
                            >
                                <span className="font-mono">
                                    {suggestion.barcode}
                                </span>
                                <span className="flex items-center gap-2">
                                    {t('admin.catalogue.businesses', {
                                        count: suggestion.businesses,
                                    })}
                                    {suggestion.names.length > 1 &&
                                        suggestion.businesses >= agreement && (
                                            <Badge variant="secondary">
                                                {t(
                                                    'admin.catalogue.suggestions.names_differ',
                                                )}
                                            </Badge>
                                        )}
                                </span>
                                <span className="space-y-0.5">
                                    {suggestion.names.map((name) => (
                                        <span key={name.name} className="block">
                                            {name.name}{' '}
                                            <span className="text-muted-foreground">
                                                ({name.businesses})
                                            </span>
                                        </span>
                                    ))}
                                </span>
                            </Link>
                        ))}
                    </div>
                )}

                <SimplePager
                    pagination={pagination}
                    href={(page) =>
                        catalogue.suggestions.url({
                            query: page > 1 ? { page } : {},
                        })
                    }
                />
            </div>
        </>
    );
}

CatalogueSuggestions.layout = {
    breadcrumbs: [
        { title: 'admin.catalogue.title', href: index() },
        {
            title: 'admin.catalogue.suggestions.title',
            href: catalogue.suggestions(),
        },
    ],
};
