import { TriangleAlert } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTrans } from '@/hooks/use-trans';

export type Margin = {
    percent: string | null;
    profit: string;
    below_cost: boolean;
};

/**
 * The margin on the Retail price, worked out on the server (ADR 0017), or a
 * warning when the price is below cost. For a pack, the cost is that of its
 * units (ADR 0020).
 */
export function MarginNote({
    margin,
    currency,
    pack = false,
}: {
    margin: Margin;
    currency: string;
    pack?: boolean;
}) {
    const { t } = useTrans();

    if (margin.below_cost) {
        return (
            <Alert variant="destructive" data-test="below-cost-warning">
                <TriangleAlert />
                <AlertDescription>
                    {t(
                        pack
                            ? 'backoffice.products.pack_below_cost'
                            : 'backoffice.products.below_cost_warning',
                        { amount: margin.profit.replace('-', ''), currency },
                    )}
                </AlertDescription>
            </Alert>
        );
    }

    return (
        <p className="text-sm text-muted-foreground" data-test="margin">
            {margin.percent !== null &&
                t(
                    pack
                        ? 'backoffice.products.pack_margin_hint'
                        : 'backoffice.products.margin_hint',
                    {
                        percent: margin.percent,
                        profit: margin.profit,
                        currency,
                    },
                )}
        </p>
    );
}
