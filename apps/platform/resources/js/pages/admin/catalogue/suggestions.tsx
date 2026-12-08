import { Head, Link } from '@inertiajs/react';
import { ChevronRight, ScanBarcode } from 'lucide-react';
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
} from '@/components/data-table';
import type { Pagination } from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Hint } from '@/components/hint';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import catalogue, { index } from '@/routes/admin/catalogue';

type Suggestion = {
    barcode: string;
    businesses: number;
    names: { name: string; businesses: number }[];
};

type Props = {
    suggestions: Suggestion[];
    pagination: Pagination;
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

            <div className="w-full space-y-6 px-4 py-6">
                <div>
                    <Heading
                        title={t('admin.catalogue.suggestions.title')}
                        description={t(
                            'admin.catalogue.suggestions.description',
                        )}
                    />
                    <Hint className="-mt-3">
                        {t('admin.catalogue.suggestions.hint', {
                            count: agreement,
                        })}
                    </Hint>
                </div>

                <Card className="gap-0 py-0">
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('admin.catalogue.columns.barcode')}
                            </Th>
                            <Th>{t('admin.catalogue.columns.names')}</Th>
                            <Th last>
                                <span className="sr-only">
                                    {t('backoffice.table.actions')}
                                </span>
                            </Th>
                        </TableHead>
                        <TableBody>
                            {suggestions.length === 0 && (
                                <EmptyRow columns={3}>
                                    <EmptyState
                                        icon={ScanBarcode}
                                        tone="bg-success/16 text-success"
                                        title={t(
                                            'admin.catalogue.suggestions.none_title',
                                        )}
                                        description={t(
                                            'admin.catalogue.suggestions.none',
                                        )}
                                    />
                                </EmptyRow>
                            )}
                            {suggestions.map((suggestion) => (
                                <TableRow
                                    key={suggestion.barcode}
                                    data-test="suggestion-row"
                                >
                                    <Td first>
                                        <div className="flex items-center gap-3">
                                            <IconTile
                                                icon={ScanBarcode}
                                                tone="bg-warning/16 text-warning"
                                            />
                                            <div>
                                                <Link
                                                    href={catalogue.show(
                                                        suggestion.barcode,
                                                    )}
                                                    className="font-mono font-medium hover:text-primary"
                                                >
                                                    {suggestion.barcode}
                                                </Link>
                                                <div className="flex flex-wrap items-center gap-2 text-[0.8125rem] text-muted-foreground">
                                                    {t(
                                                        'admin.catalogue.businesses',
                                                        {
                                                            count: suggestion.businesses,
                                                        },
                                                    )}
                                                    {suggestion.names.length >
                                                        1 &&
                                                        suggestion.businesses >=
                                                            agreement && (
                                                            <Badge variant="warning">
                                                                {t(
                                                                    'admin.catalogue.suggestions.names_differ',
                                                                )}
                                                            </Badge>
                                                        )}
                                                </div>
                                            </div>
                                        </div>
                                    </Td>
                                    <Td>
                                        {suggestion.names.map((name) => (
                                            <div key={name.name}>
                                                {name.name}{' '}
                                                <span className="text-muted-foreground">
                                                    ({name.businesses})
                                                </span>
                                            </div>
                                        ))}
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
                                                    suggestion.barcode,
                                                )}
                                                aria-label={t(
                                                    'admin.catalogue.open',
                                                    {
                                                        barcode:
                                                            suggestion.barcode,
                                                    },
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
                        href={(page) =>
                            catalogue.suggestions.url({
                                query: page > 1 ? { page } : {},
                            })
                        }
                    />
                </Card>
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
