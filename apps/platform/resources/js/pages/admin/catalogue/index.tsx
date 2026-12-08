import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ChevronRight,
    Download,
    ScanBarcode,
    Search,
    Upload,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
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
    usePageHref,
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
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
    pagination: Pagination;
    filters: { q: string; status: Status | null };
    suggestionsWaiting: number;
    importResult: ImportResult | null;
    maxRows: number;
};

/**
 * MIG-01, ADR 0023, ADR 0024: the shared barcode catalogue in the console. Search the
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
    const pageHref = usePageHref();
    // A search or filter keeps the rows-per-page the operator chose.
    const perPage = new URL(usePage().url, 'http://localhost').searchParams.get(
        'per_page',
    );

    const query = (next: Partial<Props['filters']>, page = 1) => {
        const merged = { ...filters, ...next };

        return {
            ...(merged.q ? { q: merged.q } : {}),
            ...(merged.status ? { status: merged.status } : {}),
            ...(perPage ? { per_page: perPage } : {}),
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

            <div className="w-full space-y-6 px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0 flex-1 basis-72">
                        <Heading
                            title={t('admin.catalogue.title')}
                            description={t('admin.catalogue.description')}
                        />
                        <Hint className="-mt-3">
                            {t('admin.catalogue.hint')}
                        </Hint>
                    </div>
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

                <Card id="upload" className="scroll-mt-6">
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
                            <div className="grid w-full gap-1 sm:w-auto">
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
                                                className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 px-3 py-2 sm:grid-cols-[5rem_10rem_1fr]"
                                            >
                                                <span className="text-muted-foreground">
                                                    {t(
                                                        'admin.catalogue.upload.row',
                                                        { row: error.row },
                                                    )}
                                                </span>
                                                <span className="font-mono break-all">
                                                    {error.barcode}
                                                </span>
                                                <span className="col-span-2 text-destructive sm:col-span-1">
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

                <Card className="gap-0 py-0">
                    <div className="flex flex-wrap items-center gap-3 px-6 py-4">
                        <form
                            onSubmit={search}
                            className="flex w-full gap-2 sm:w-auto"
                        >
                            <Input
                                icon={Search}
                                className="min-w-0 flex-1 sm:w-72 sm:flex-none"
                                value={q}
                                placeholder={t('admin.catalogue.search')}
                                aria-label={t('admin.catalogue.search')}
                                onChange={(e) => setQ(e.target.value)}
                            />
                            <Button type="submit" variant="secondary">
                                {t('admin.catalogue.search_button')}
                            </Button>
                        </form>
                        <nav className="flex flex-wrap gap-2 sm:ml-auto">
                            {statuses.map((item) => (
                                <Link
                                    key={item.key ?? 'all'}
                                    href={index({
                                        query: query({ status: item.key }),
                                    })}
                                    preserveScroll
                                    className={cn(
                                        'inline-flex h-[2.375rem] items-center rounded-md px-4 text-[0.9375rem] font-medium transition-colors',
                                        filters.status === item.key
                                            ? 'bg-primary text-primary-foreground shadow-[var(--primary-shadow)]'
                                            : 'hover:bg-primary/8 hover:text-primary',
                                    )}
                                >
                                    {item.label}
                                </Link>
                            ))}
                        </nav>
                    </div>

                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('admin.catalogue.columns.product')}
                            </Th>
                            <Th>{t('admin.catalogue.columns.category')}</Th>
                            <Th>{t('admin.catalogue.columns.status')}</Th>
                            <Th>{t('admin.catalogue.columns.source')}</Th>
                            <Th last>
                                <span className="sr-only">
                                    {t('backoffice.table.actions')}
                                </span>
                            </Th>
                        </TableHead>
                        <TableBody>
                            {entries.length === 0 && (
                                <EmptyRow columns={5}>
                                    {filters.q || filters.status ? (
                                        <EmptyState
                                            icon={Search}
                                            title={t(
                                                'admin.catalogue.none_title',
                                            )}
                                            description={t(
                                                'admin.catalogue.none',
                                            )}
                                            action={
                                                <Button
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link href={index()}>
                                                        {t(
                                                            'admin.catalogue.clear',
                                                        )}
                                                    </Link>
                                                </Button>
                                            }
                                        />
                                    ) : (
                                        <EmptyState
                                            icon={ScanBarcode}
                                            title={t(
                                                'admin.catalogue.empty_title',
                                            )}
                                            description={t(
                                                'admin.catalogue.empty',
                                            )}
                                            action={
                                                <Button asChild>
                                                    <a href="#upload">
                                                        <Upload />
                                                        {t(
                                                            'admin.catalogue.upload.title',
                                                        )}
                                                    </a>
                                                </Button>
                                            }
                                        />
                                    )}
                                </EmptyRow>
                            )}
                            {entries.map((entry) => (
                                <TableRow
                                    key={entry.barcode}
                                    data-test="catalogue-row"
                                >
                                    <Td first>
                                        <div className="flex items-center gap-3">
                                            <IconTile
                                                icon={ScanBarcode}
                                                tone={
                                                    entry.status === 'published'
                                                        ? 'bg-primary/16 text-primary'
                                                        : 'bg-secondary text-secondary-foreground'
                                                }
                                            />
                                            <div className="min-w-0">
                                                <Link
                                                    href={catalogue.show(
                                                        entry.barcode,
                                                    )}
                                                    className="font-medium hover:text-primary"
                                                >
                                                    {entry.name || '—'}
                                                </Link>
                                                <div className="text-[0.8125rem] text-muted-foreground">
                                                    <span className="font-mono">
                                                        {entry.barcode}
                                                    </span>
                                                    {(entry.brand ||
                                                        entry.size) &&
                                                        ` · ${[entry.brand, entry.size].filter(Boolean).join(' · ')}`}
                                                </div>
                                            </div>
                                        </div>
                                    </Td>
                                    <Td className="text-muted-foreground">
                                        {entry.category_name ?? ''}
                                    </Td>
                                    <Td>
                                        <Badge
                                            variant={
                                                entry.status === 'published'
                                                    ? 'success'
                                                    : 'secondary'
                                            }
                                        >
                                            {t(
                                                `admin.catalogue.status.${entry.status}`,
                                            )}
                                        </Badge>
                                    </Td>
                                    <Td className="text-muted-foreground">
                                        {t(
                                            `admin.catalogue.source.${entry.source}`,
                                        )}
                                        <div className="text-[0.8125rem]">
                                            {t('admin.catalogue.businesses', {
                                                count: entry.businesses,
                                            })}
                                        </div>
                                    </Td>
                                    <Td last className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-9"
                                            asChild
                                        >
                                            <Link
                                                href={catalogue.show(
                                                    entry.barcode,
                                                )}
                                                aria-label={t(
                                                    'admin.catalogue.open',
                                                    { barcode: entry.barcode },
                                                )}
                                            >
                                                <ChevronRight className="size-5" />
                                            </Link>
                                        </Button>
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

SharedCatalogue.layout = {
    breadcrumbs: [{ title: 'admin.catalogue.title', href: index() }],
};
