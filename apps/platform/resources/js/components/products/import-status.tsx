import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';

export type ImportCounts = {
    rows: number;
    created: number;
    updated: number;
    unchanged: number;
    errors: number;
    categories_created: number;
};

/** A product import as the pages show it (ADR 0022). */
export type ImportSummary = {
    id: string;
    file_name: string;
    status: 'previewed' | 'imported' | 'expired';
    rows: number;
    counts: ImportCounts | null;
    created_at: string | null;
    imported_at: string | null;
};

export function ImportStatus({ status }: { status: ImportSummary['status'] }) {
    const { t } = useTrans();

    return (
        <Badge variant={status === 'imported' ? 'default' : 'outline'}>
            {t(`backoffice.products.import.status.${status}`)}
        </Badge>
    );
}
