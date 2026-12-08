import { Head, Link, useForm } from '@inertiajs/react';
import { Download, FileSpreadsheet, Upload } from 'lucide-react';
import type { FormEvent } from 'react';
import {
    DataTable,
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
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import {
    ImportStatus,
    type ImportSummary,
} from '@/components/products/import-status';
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
import { formatMoment } from '@/lib/format';
import { index } from '@/routes/business/products';
import importRoutes from '@/routes/business/products/import';

type Props = {
    imports: ImportSummary[];
    pagination: Pagination;
    columns: string[];
    maxRows: number;
};

/** The columns explained on the page, in the template's order. */
const EXPLAINED = [
    'Name',
    'Variant',
    'Category',
    'SKU',
    'Barcodes',
    'Unit',
    'Cost',
    'Price at till',
    'VAT',
    'Pack name',
    'Pack size',
    'Pack barcode',
] as const;

/**
 * MIG-03, ADR 0022: import products from a CSV file. Download the template,
 * fill it in a spreadsheet, upload it, check the preview, then import.
 */
export default function ProductImportPage({
    imports,
    pagination,
    columns,
    maxRows,
}: Props) {
    const { t } = useTrans();
    const pageHref = usePageHref();
    const form = useForm<{ file: File | null }>({ file: null });

    const upload = (event: FormEvent): void => {
        event.preventDefault();
        form.post(importRoutes.store.url(), { forceFormData: true });
    };

    return (
        <>
            <Head title={t('backoffice.products.import.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.products.import.title')}
                    description={t('backoffice.products.import.description', {
                        max: maxRows.toLocaleString(),
                    })}
                    hint={t('backoffice.products.import.csv_term')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.import.step_template')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.products.import.template_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <Button variant="outline" asChild>
                            <a
                                href={importRoutes.template.url()}
                                data-test="import-template"
                            >
                                <Download />
                                {t(
                                    'backoffice.products.import.download_template',
                                )}
                            </a>
                        </Button>
                        <dl className="grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[10rem_1fr]">
                            {EXPLAINED.filter((column) =>
                                columns.includes(column),
                            ).map((column) => (
                                <div key={column} className="contents">
                                    <dt className="font-medium">{column}</dt>
                                    <dd className="text-muted-foreground">
                                        {t(
                                            `backoffice.products.import.columns.${column}`,
                                        )}
                                    </dd>
                                </div>
                            ))}
                            <dt className="font-medium">
                                {t('backoffice.products.import.price_columns')}
                            </dt>
                            <dd className="text-muted-foreground">
                                {t(
                                    'backoffice.products.import.price_columns_hint',
                                )}
                            </dd>
                        </dl>
                        <p className="text-sm text-muted-foreground">
                            {t('backoffice.products.import.matching_hint')}
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.products.import.step_upload')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.products.import.upload_hint')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={upload}
                            className="flex flex-wrap items-start gap-3"
                        >
                            <div className="grid w-full gap-1 sm:w-auto">
                                <Input
                                    type="file"
                                    accept=".csv,text/csv"
                                    aria-label={t(
                                        'backoffice.products.import.file',
                                    )}
                                    onChange={(e) =>
                                        form.setData(
                                            'file',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                                <InputError message={form.errors.file} />
                            </div>
                            <Button
                                type="submit"
                                disabled={form.processing || !form.data.file}
                                data-test="import-upload"
                            >
                                {form.processing ? <Spinner /> : <Upload />}
                                {t('backoffice.products.import.check')}
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                {pagination.total > 0 && (
                    <Card className="gap-0 py-0">
                        <h2 className="px-6 py-5 text-lg font-medium">
                            {t('backoffice.products.import.recent')}
                        </h2>
                        <DataTable>
                            <TableHead>
                                <Th first>
                                    {t(
                                        'backoffice.products.import.history_columns.file',
                                    )}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.products.import.history_columns.status',
                                    )}
                                </Th>
                                <Th>
                                    {t(
                                        'backoffice.products.import.history_columns.date',
                                    )}
                                </Th>
                                <Th last>
                                    {t(
                                        'backoffice.products.import.history_columns.results',
                                    )}
                                </Th>
                            </TableHead>
                            <TableBody>
                                {imports.map((item) => (
                                    <TableRow key={item.id}>
                                        <Td first>
                                            <div className="flex items-center gap-3">
                                                <IconTile
                                                    icon={FileSpreadsheet}
                                                    tone="bg-success/16 text-success"
                                                />
                                                <Link
                                                    href={importRoutes.show(
                                                        item.id,
                                                    )}
                                                    className="font-medium hover:text-primary"
                                                >
                                                    {item.file_name}
                                                </Link>
                                            </div>
                                        </Td>
                                        <Td>
                                            <ImportStatus
                                                status={item.status}
                                            />
                                        </Td>
                                        <Td className="text-muted-foreground">
                                            {item.created_at &&
                                                formatMoment(item.created_at)}
                                        </Td>
                                        <Td
                                            last
                                            className="text-muted-foreground"
                                        >
                                            {item.counts &&
                                                t(
                                                    'backoffice.products.import.counts',
                                                    {
                                                        created:
                                                            item.counts.created,
                                                        updated:
                                                            item.counts.updated,
                                                        errors: item.counts
                                                            .errors,
                                                    },
                                                )}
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
                )}
            </div>
        </>
    );
}

ProductImportPage.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
