import { Head, Link, router, useForm } from '@inertiajs/react';
import { Download, Search, Upload } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { SimplePager, type SimplePagination } from '@/components/simple-pager';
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
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import catalogue, { index } from '@/routes/admin/catalogue';

type Status = 'published' | 'rejected';

type Entry = {
    barcode: string;
    name: string;
    brand: string | null;
    size: string | null;
    category_name: string | null;
    status: Status;
    source: 'operator' | 'agreement';
    businesses: number;
};

type ImportResult = {
    added: number;
    changed: number;
    unchanged: number;
    errors: { row: number; barcode: string; message: string }[];
};

type Props = {
    entries: Entry[];
    pagination: SimplePagination;
    filters: { q: string; status: Status | null };
    suggestionsWaiting: number;
    importResult: ImportResult | null;
    maxRows: number;
};

/**
 * MIG-01, ADR 0023: the shared barcode catalogue in the console. Search the
 * entries, open one to edit, publish or reject it, see the barcodes
 * businesses suggested, and upload entries from a CSV.
 */
export default function SharedCatalogue({
    entries,
    pagination,
    filters,
    suggestionsWaiting,
    importResult,
    maxRows,
}: Props) {
    const { t } = useTrans();
    const [q, setQ] = useState(filters.q);
    const upload = useForm<{ file: File | null }>({ file: null });

    const query = (next: Partial<Props['filters']>, page = 1) => {
        const merged = { ...filters, ...next };

        return {
            ...(merged.q ? { q: merged.q } : {}),
            ...(merged.status ? { status: merged.status } : {}),
            ...(page > 1 ? { page } : {}),
        };
    };

    const search = (event: FormEvent): void => {
        event.preventDefault();
        router.get(
            index.url({ query: query({ q }) }),
            {},
            { preserveState: true },
        );
    };

    const send = (event: FormEvent): void => {
        event.preventDefault();
        upload.post(catalogue.import.url(), {
            forceFormData: true,
            onSuccess: () => upload.reset(),
        });
    };

    const statuses: { key: Status | null; label: string }[] = [
        { key: null, label: t('admin.catalogue.filters.all') },
        { key: 'published', label: t('admin.catalogue.status.published') },
        { key: 'rejected', label: t('admin.catalogue.status.rejected') },
    ];

    return (
        <>
            <Head title={t('admin.catalogue.title')} />

            <div className="w-full max-w-6xl space-y-6 px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        variant="small"
                        title={t('admin.catalogue.title')}
                        description={t('admin.catalogue.description', {
                            count: pagination.total,
                        })}
                    />
                    <Button variant="outline" asChild>
                        <Link
                            href={catalogue.suggestions()}
                            data-test="catalogue-suggestions"
                        >
                            {t('admin.catalogue.suggestions_link', {
                                count: suggestionsWaiting,
                            })}
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('admin.catalogue.upload.title')}
                        </CardTitle>
                        <CardDescription>
                            {t('admin.catalogue.upload.description', {
                                max: maxRows.toLocaleString(),
                            })}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form
                            onSubmit={send}
                            className="flex flex-wrap items-start gap-3"
                        >
                            <div className="grid gap-1">
                                <Input
                                    type="file"
                                    accept=".csv,text/csv"
                                    aria-label={t(
                                        'admin.catalogue.upload.file',
                                    )}
                                    onChange={(e) =>
                                        upload.setData(
                                            'file',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                                <InputError message={upload.errors.file} />
                            </div>
                            <Button
                                type="submit"
                                disabled={
                                    upload.processing || !upload.data.file
                                }
                                data-test="catalogue-upload"
                            >
                                {upload.processing ? <Spinner /> : <Upload />}
                                {t('admin.catalogue.upload.submit')}
                            </Button>
                            <Button variant="ghost" asChild>
                                <a href={catalogue.template.url()}>
                                    <Download />
                                    {t('admin.catalogue.upload.template')}
                                </a>
                            </Button>
                        </form>

                        {importResult && (
                            <div
                                className="space-y-2 text-sm"
                                data-test="catalogue-import-result"
                            >
                                <p>
                                    {t('admin.catalogue.upload.result', {
                                        added: importResult.added,
                                        changed: importResult.changed,
                                        unchanged: importResult.unchanged,
                                        errors: importResult.errors.length,
                                    })}
                                </p>
                                {importResult.errors.length > 0 && (
                                    <ul className="divide-y rounded-md border">
                                        {importResult.errors.map((error) => (
                                            <li
                                                key={error.row}
                                                className="grid grid-cols-[5rem_10rem_1fr] gap-3 px-3 py-2"
                                            >
                                                <span className="text-muted-foreground">
                                                    {t(
                                                        'admin.catalogue.upload.row',
                                                        { row: error.row },
                                                    )}
                                                </span>
                                                <span className="font-mono">
                                                    {error.barcode}
                                                </span>
                                                <span className="text-destructive">
                                                    {error.message}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        )}
                    </CardContent>
                </Card>

                <div className="flex flex-wrap items-center gap-3">
                    <form onSubmit={search} className="flex gap-2">
                        <Input
                            icon={Search}
                            className="w-72"
                            value={q}
                            placeholder={t('admin.catalogue.search')}
                            aria-label={t('admin.catalogue.search')}
                            onChange={(e) => setQ(e.target.value)}
                        />
                        <Button type="submit" variant="outline">
                            {t('admin.catalogue.search_button')}
                        </Button>
                    </form>
                    <nav className="flex flex-wrap gap-2">
                        {statuses.map((item) => (
                            <Link
                                key={item.key ?? 'all'}
                                href={index({
                                    query: query({ status: item.key }),
                                })}
                                preserveScroll
                                className={cn(
                                    'rounded-full border px-3 py-1 text-sm',
                                    filters.status === item.key
                                        ? 'border-foreground bg-foreground text-background'
                                        : 'hover:bg-muted',
                                )}
                            >
                                {item.label}
                            </Link>
                        ))}
                    </nav>
                </div>

                {entries.length === 0 ? (
                    <p className="rounded-md border border-dashed p-6 text-sm text-muted-foreground">
                        {t('admin.catalogue.none')}
                    </p>
                ) : (
                    <div className="divide-y rounded-md border">
                        {entries.map((entry) => (
                            <Link
                                key={entry.barcode}
                                href={catalogue.show(entry.barcode)}
                                className="grid gap-x-6 gap-y-1 px-4 py-3 text-sm hover:bg-muted/50 md:grid-cols-[10rem_minmax(14rem,2fr)_minmax(8rem,1fr)_minmax(10rem,1fr)]"
                                data-test="catalogue-row"
                            >
                                <span className="font-mono">
                                    {entry.barcode}
                                </span>
                                <span>
                                    <span className="font-medium">
                                        {entry.name || '—'}
                                    </span>
                                    {(entry.brand || entry.size) && (
                                        <span className="text-muted-foreground">
                                            {' · '}
                                            {[entry.brand, entry.size]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    )}
                                </span>
                                <span className="text-muted-foreground">
                                    {entry.category_name ?? ''}
                                </span>
                                <span className="flex flex-wrap items-center gap-2">
                                    <Badge
                                        variant={
                                            entry.status === 'published'
                                                ? 'default'
                                                : 'secondary'
                                        }
                                    >
                                        {t(
                                            `admin.catalogue.status.${entry.status}`,
                                        )}
                                    </Badge>
                                    <span className="text-muted-foreground">
                                        {t(
                                            `admin.catalogue.source.${entry.source}`,
                                        )}
                                        {' · '}
                                        {t('admin.catalogue.businesses', {
                                            count: entry.businesses,
                                        })}
                                    </span>
                                </span>
                            </Link>
                        ))}
                    </div>
                )}

                <SimplePager
                    pagination={pagination}
                    href={(page) => index.url({ query: query({}, page) })}
                />
            </div>
        </>
    );
}

SharedCatalogue.layout = {
    breadcrumbs: [{ title: 'admin.catalogue.title', href: index() }],
};
