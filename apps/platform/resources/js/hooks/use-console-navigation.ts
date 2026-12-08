import { usePage } from '@inertiajs/react';
import {
    Building,
    Landmark,
    Package,
    Percent,
    ScanBarcode,
} from 'lucide-react';
import { useTrans } from '@/hooks/use-trans';
import { index as sharedCatalogue } from '@/routes/admin/catalogue';
import { index as clients } from '@/routes/admin/clients';
import { index as imttRates } from '@/routes/admin/imtt-rates';
import { index as plans } from '@/routes/admin/plans';
import { index as taxRates } from '@/routes/admin/tax-rates';
import type { NavItem } from '@/types';
import { navBadge } from '@/lib/nav-badge';

/**
 * The operator console's pages (ADR 0015), for the sidebar and the navbar
 * search. Empty for anyone who is not a platform operator.
 */
export function useConsoleNavigation(): NavItem[] {
    const { auth, navCounts } = usePage().props;
    const { t } = useTrans();

    if (!auth.user.is_platform_operator) {
        return [];
    }

    return [
        { title: t('admin.nav.clients'), href: clients(), icon: Building },
        { title: t('admin.nav.plans'), href: plans(), icon: Package },
        { title: t('admin.nav.tax_rates'), href: taxRates(), icon: Percent },
        { title: t('admin.nav.imtt_rates'), href: imttRates(), icon: Landmark },
        {
            title: t('admin.nav.catalogue'),
            href: sharedCatalogue(),
            icon: ScanBarcode,
            badge: navBadge(navCounts?.catalogue_suggestions, (count) =>
                t('backoffice.nav.badge_suggestions', { count }),
            ),
        },
    ];
}
