import { Head, useForm } from '@inertiajs/react';
import { Download, Upload } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { rowErrors } from '@/lib/import-errors';
import creditBook from '@/routes/business/credit-book';
import importRoutes from '@/routes/business/credit-book/import';

const STEPS = ['one', 'two', 'three', 'four'] as const;

/**
 * CRD-07, MIG-07, ADR 0033 part 10: opening balances from the paper credit
 * book. Download the template, fill it in a spreadsheet and upload it;
 * every row is checked first and nothing is saved unless all are good.
 */
export default function CreditImport({ max_rows }: { max_rows: number }) {
    const { t } = useTrans();
    const form = useForm<{ file: File | null }>({ file: null });
    const mistakes = rowErrors(form.errors as Record<string, string>);

    const upload = (event: FormEvent): void => {
        event.preventDefault();
        form.post(importRoutes.store.url(), { forceFormData: true });
    };

    return (
        <>
            <Head title={t('backoffice.credit.import.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.credit.import.title')}
                    description={t('backoffice.credit.import.description')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.credit.import.template')}
                        </CardTitle>
                        <CardDescription>
                            {t('backoffice.credit.import.errors.too_many', {
                                max: max_rows.toLocaleString(),
                            })}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <Button variant="outline" asChild>
                            <a
                                href={importRoutes.template.url()}
                                data-test="credit-import-template"
                            >
                                <Download />
                                {t('backoffice.credit.import.template')}
                            </a>
                        </Button>
                        <ol className="list-decimal space-y-1 pl-5 text-[0.875rem] text-muted-foreground">
                            {STEPS.map((step) => (
                                <li key={step}>
                                    {t(
                                        `backoffice.credit.import.steps.${step}`,
                                    )}
                                </li>
                            ))}
                        </ol>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.credit.import.file')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <form
                            onSubmit={upload}
                            className="flex flex-wrap items-start gap-3"
                        >
                            <div className="grid w-full gap-1 sm:w-auto">
                                <Input
                                    type="file"
                                    accept=".csv,text/csv"
                                    aria-label={t(
                                        'backoffice.credit.import.file',
                                    )}
                                    onChange={(e) =>
                                        form.setData(
                                            'file',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                    data-test="credit-import-file"
                                />
                                <InputError message={form.errors.file} />
                            </div>
                            <Button
                                type="submit"
                                disabled={form.processing || !form.data.file}
                                data-test="credit-import-upload"
                            >
                                {form.processing ? <Spinner /> : <Upload />}
                                {t('backoffice.credit.import.submit')}
                            </Button>
                        </form>
                        {mistakes.length > 0 && (
                            <Alert
                                variant="destructive"
                                data-test="credit-import-mistakes"
                            >
                                <AlertTitle>
                                    {t('backoffice.credit.import.mistakes')}
                                </AlertTitle>
                                <AlertDescription>
                                    <ul className="list-disc space-y-0.5 pl-5">
                                        {mistakes.map((message) => (
                                            <li key={message}>{message}</li>
                                        ))}
                                    </ul>
                                </AlertDescription>
                            </Alert>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

CreditImport.layout = {
    breadcrumbs: [
        { title: 'backoffice.credit_book.title', href: creditBook.index() },
        {
            title: 'backoffice.credit.import.title',
            href: importRoutes.index(),
        },
    ],
};
