import { Head } from '@inertiajs/react';
import { MessageCircle } from 'lucide-react';
import {
    DataTable,
    EmptyRow,
    TableBody,
    TableHead,
    TableRow,
    Td,
    Th,
} from '@/components/data-table';
import { EmptyState } from '@/components/empty-state';
import Heading from '@/components/heading';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';

type Month = { month: string; kind: string; channel: string; count: number };

type Props = {
    this_month: number;
    months: Month[];
};

/** "2026-12" as the browser names the month, e.g. "December 2026". */
const monthName = (month: string): string => {
    const [year, number] = month.split('-').map(Number);

    return new Date(year, number - 1, 1).toLocaleDateString(undefined, {
        month: 'long',
        year: 'numeric',
    });
};

/**
 * NOT-05, ADR 0032 part 9: messages sent to customers per month, by kind
 * and way, so the owner can see what messaging costs once WhatsApp sending
 * is set up.
 */
export default function Messages({ this_month, months }: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.messages.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.messages.title')}
                    description={t('backoffice.messages.description')}
                />

                <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                    <Card data-test="messages-this-month">
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.messages.this_month')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-medium tabular-nums">
                                {t('backoffice.messages.this_month_count', {
                                    count: this_month,
                                })}
                            </div>
                        </CardContent>
                    </Card>
                </div>

                <Card className="gap-0 py-0">
                    <DataTable>
                        <TableHead>
                            <Th first>
                                {t('backoffice.messages.columns.month')}
                            </Th>
                            <Th>{t('backoffice.messages.columns.kind')}</Th>
                            <Th>{t('backoffice.messages.columns.channel')}</Th>
                            <Th last className="text-right">
                                {t('backoffice.messages.columns.count')}
                            </Th>
                        </TableHead>
                        <TableBody>
                            {months.length === 0 && (
                                <EmptyRow columns={4}>
                                    <EmptyState
                                        icon={MessageCircle}
                                        tone="bg-secondary text-secondary-foreground"
                                        title={t('backoffice.messages.empty')}
                                        description={t(
                                            'backoffice.messages.empty_hint',
                                        )}
                                    />
                                </EmptyRow>
                            )}
                            {months.map((row) => (
                                <TableRow
                                    key={`${row.month}-${row.kind}-${row.channel}`}
                                    data-test="messages-row"
                                >
                                    <Td first>{monthName(row.month)}</Td>
                                    <Td>
                                        {t(
                                            `backoffice.messages.kinds.${row.kind}`,
                                        )}
                                    </Td>
                                    <Td>
                                        {t(
                                            `backoffice.messages.channels.${row.channel}`,
                                        )}
                                    </Td>
                                    <Td
                                        last
                                        className="text-right tabular-nums"
                                    >
                                        {row.count}
                                    </Td>
                                </TableRow>
                            ))}
                        </TableBody>
                    </DataTable>
                </Card>
            </div>
        </>
    );
}
