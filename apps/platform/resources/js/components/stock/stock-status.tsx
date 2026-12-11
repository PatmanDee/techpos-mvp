import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';

/**
 * A stock level's status (ADR 0027), worst first: below zero, out of
 * stock, running low. Nothing for stock above its low-stock level.
 */
export function StockStatusBadge({
    status,
}: {
    status: 'below_zero' | 'out' | 'low' | null;
}) {
    const { t } = useTrans();

    if (status === null) {
        return null;
    }

    const variant =
        status === 'below_zero'
            ? 'destructive'
            : status === 'out'
              ? 'secondary'
              : 'warning';

    return (
        <Badge variant={variant} data-test={`stock-status-${status}`}>
            {t(`backoffice.stock.statuses.${status}`)}
        </Badge>
    );
}

/** A change in stock with its sign: "+20", "-3". */
export function signed(change: string): string {
    return change.startsWith('-') || change === '0' ? change : `+${change}`;
}
