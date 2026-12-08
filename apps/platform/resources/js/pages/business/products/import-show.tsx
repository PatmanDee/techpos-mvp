import { Head, Link, useForm } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import {
    ImportStatus,
    type ImportCounts,
    type ImportSummary,
} from '@/components/products/import-status';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { index } from '@/routes/business/products';
import importRoutes from '@/routes/business/products/import';

type Row = {
    line: number;
    status: 'created' | 'updated' | 'unchanged' | 'error';
    product: string | null;
    column: string | null;
    message: string | null;
};

type Props = {
    import: ImportSummary;
    results: {
        counts?: ImportCounts;
        rows?: Row[];
        file_errors?: string[];
        costs_ignored?: boolean;
    };
};

const STATUS_VARIANT = {
    created: 'default',
    updated: 'secondary',
    unchanged: 'outline',
    error: 'destructive',
} as const;

/**
 * MIG-03, ADR 0022: what an uploaded file would do (or did), row by row.
 * Importing saves the good rows; the bad ones download as a CSV to fix.
 */
export default function ProductImportShow({ import: item, results }: Props) {
    const { t } = useTrans();
    const form = useForm({});
    const [onlyErrors, setOnlyErrors] = useState(false);
    const counts = results.counts;
    const rows = results.rows ?? [];
    const fileErrors = results.file_errors ?? [];
    const shown = onlyErrors
        ? rows.filter((row) => row.status === 'error')
        : rows;
    const previewed = item.status === 'previewed';
    const good = counts ? counts.created + counts.updated : 0;

    return (
        <>
            <Head title={item.file_name} />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={item.file_name}
                        description={
                            previewed
                                ? t('backoffice.products.import.preview_hint')
                                : t('backoffice.products.import.done_hint')
                        }
                    />
                    <ImportStatus status={item.status} />
                </div>

                {fileErrors.length > 0 ? (
                    <Card data-test="import-file-errors">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.products.import.file_problem')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <ul className="list-disc pl-5 text-sm text-destructive">
                                {fileErrors.map((error) => (
                                    <li key={error}>{error}</li>
                                ))}
                            </ul>
                            <Button variant="outline" asChild>
                                <Link href={importRoutes.index()}>
                                    {t(
                                        'backoffice.products.import.upload_again',
                                    )}
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    counts && (
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {previewed
                                        ? t(
                                              'backoffice.products.import.will_happen',
                                          )
                                        : t(
                                              'backoffice.products.import.happened',
                                          )}
                                </CardTitle>
                                <CardDescription>
                                    {t('backoffice.products.import.summary', {
                                        rows: counts.rows,
                                        created: counts.created,
                                        updated: counts.updated,
                                        unchanged: counts.unchanged,
                                        errors: counts.errors,
                                    })}
                                    {counts.categories_created > 0 &&
                                        ` ${t(
                                            'backoffice.products.import.categories_created',
                                            {
                                                count: counts.categories_created,
                                            },
                                        )}`}
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                {results.costs_ignored && (
                                    <p className="text-sm text-amber-700 dark:text-amber-400">
                                        {t(
                                            'backoffice.products.import.costs_ignored',
                                        )}
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-3">
                                    {previewed && good > 0 && (
                                        <Button
                                            disabled={form.processing}
                                            onClick={() =>
                                                form.post(
                                                    importRoutes.update.url(
                                                        item.id,
                                                    ),
                                                )
                                            }
                                            data-test="import-save"
                                        >
                                            {form.processing && <Spinner />}
                                            {t(
                                                'backoffice.products.import.import_good',
                                                { count: good },
                                            )}
                                        </Button>
                                    )}
                                    {counts.errors > 0 && (
                                        <Button variant="outline" asChild>
                                            <a
                                                href={importRoutes.errors.url(
                                                    item.id,
                                                )}
                                                data-test="import-errors"
                                            >
                                                <Download />
                                                {t(
                                                    'backoffice.products.import.download_errors',
                                                )}
                                            </a>
                                        </Button>
                                    )}
                                    <Button variant="ghost" asChild>
                                        <Link
                                            href={
                                                previewed
                                                    ? importRoutes.index()
                                                    : index()
                                            }
                                        >
                                            {previewed
                                                ? t(
                                                      'backoffice.products.import.upload_again',
                                                  )
                                                : t(
                                                      'backoffice.products.import.to_products',
                                                  )}
                                        </Link>
                                    </Button>
                                </div>
                                <InputError
                                    message={
                                        (form.errors as Record<string, string>)
                                            .import
                                    }
                                />
                            </CardContent>
                        </Card>
                    )
                )}

                {rows.length > 0 && (
                    <Card>
                        <CardHeader>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <CardTitle>
                                    {t('backoffice.products.import.rows')}
                                </CardTitle>
                                {counts && counts.errors > 0 && (
                                    <div className="flex items-center gap-2">
                                        <Checkbox
                                            id="only-errors"
                                            checked={onlyErrors}
                                            onCheckedChange={(checked) =>
                                                setOnlyErrors(checked === true)
                                            }
                                        />
                                        <Label htmlFor="only-errors">
                                            {t(
                                                'backoffice.products.import.only_errors',
                                            )}
                                        </Label>
                                    </div>
                                )}
                            </div>
                        </CardHeader>
                        <CardContent>
                            <div className="overflow-x-auto rounded-md border">
                                <table className="w-full text-sm">
                                    <thead className="bg-muted/50 text-left text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2 font-medium">
                                                {t(
                                                    'backoffice.products.import.row',
                                                )}
                                            </th>
                                            <th className="px-4 py-2 font-medium">
                                                {t('backoffice.products.name')}
                                            </th>
                                            <th className="px-4 py-2 font-medium">
                                                {t(
                                                    'backoffice.products.import.outcome',
                                                )}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {shown.map((row) => (
                                            <tr
                                                key={row.line}
                                                data-test="import-row"
                                            >
                                                <td className="px-4 py-2 tabular-nums">
                                                    {row.line}
                                                </td>
                                                <td className="px-4 py-2">
                                                    {row.product ?? '—'}
                                                </td>
                                                <td className="px-4 py-2">
                                                    <Badge
                                                        variant={
                                                            STATUS_VARIANT[
                                                                row.status
                                                            ]
                                                        }
                                                    >
                                                        {t(
                                                            `backoffice.products.import.row_status.${row.status}`,
                                                        )}
                                                    </Badge>
                                                    {row.message && (
                                                        <span className="ml-2 text-muted-foreground">
                                                            {row.column &&
                                                                `${row.column}: `}
                                                            {row.message}
                                                        </span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

ProductImportShow.layout = {
    breadcrumbs: [{ title: 'backoffice.products.title', href: index() }],
};
