import { usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    History,
    BadgeCheck,
    Building2,
    Coins,
    CreditCard,
    FolderTree,
    LayoutGrid,
    List,
    Plus,
    Settings,
    ShieldCheck,
    Smartphone,
    Store,
    Tags,
    Upload,
    Users,
} from 'lucide-react';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { dashboard } from '@/routes';
import { activity as activityPage, plan } from '@/routes/business';
import { index as categories } from '@/routes/business/categories';
import { index as currencies } from '@/routes/business/currencies';
import { edit as businessDetails } from '@/routes/business/details';
import { index as devices } from '@/routes/business/devices';
import { index as employees } from '@/routes/business/employees';
import { index as exchangeRates } from '@/routes/business/exchange-rates';
import { index as paymentMethods } from '@/routes/business/payment-methods';
import { index as priceLevels } from '@/routes/business/price-levels';
import {
    create as newProduct,
    index as products,
} from '@/routes/business/products';
import { index as productImport } from '@/routes/business/products/import';
import { index as roles } from '@/routes/business/roles';
import { index as shops } from '@/routes/business/shops';
import type { NavItem } from '@/types';
import { navBadge } from '@/lib/nav-badge';

type Entry = NavItem & {
    permission: string;
    /**
     * The modules the page needs, any one of them (ADR 0016); Core pages
     * need none.
     */
    modules?: string[];
};

/** The catalogue serves both the till and stock (ADR 0017). */
const CATALOGUE_MODULES = ['selling', 'inventory'];

export type BusinessNavigation = {
    /** Top-level links: the dashboard, and Settings when any tab is open to the person. */
    main: NavItem[];
    products: NavItem[];
    staff: NavItem[];
    shops: NavItem[];
    /** The Settings page's tabs (ADR 0024). */
    settings: NavItem[];
    /** Who did what, and when (LPV-03): for people with "View activity". */
    activity: NavItem[];
};

/**
 * The back-office navigation (ADR 0014, ADR 0024), showing only the pages
 * the person may open in the current business and the modules its plan
 * includes (ADR 0016). The server checks again on every request.
 */
export function useBusinessNavigation(): BusinessNavigation {
    const { t } = useTrans();
    const { can } = usePermissions();
    const { auth, navCounts } = usePage().props;

    const visible = (entries: Entry[]): NavItem[] =>
        entries
            .filter(
                (item) =>
                    can(item.permission) &&
                    (item.modules === undefined ||
                        item.modules.some((module) =>
                            auth.modules.includes(module),
                        )),
            )
            .map(
                ({ permission: _permission, modules: _modules, ...item }) =>
                    item,
            );

    const catalogue = (
        title: string,
        href: NavItem['href'],
        icon: NavItem['icon'],
    ): Entry => ({
        title,
        href,
        icon,
        permission: 'catalogue.manage',
        modules: CATALOGUE_MODULES,
    });

    const settings = visible([
        {
            title: t('backoffice.nav.business'),
            href: businessDetails(),
            icon: Building2,
            permission: 'settings.manage',
        },
        {
            title: t('backoffice.nav.currencies'),
            href: currencies(),
            icon: Coins,
            permission: 'settings.manage',
        },
        {
            title: t('backoffice.nav.exchange_rates'),
            href: exchangeRates(),
            icon: ArrowLeftRight,
            permission: 'rates.manage',
            modules: ['selling'],
        },
        {
            title: t('backoffice.nav.payment_methods'),
            href: paymentMethods(),
            icon: CreditCard,
            permission: 'payments.manage',
            modules: ['selling'],
        },
        {
            title: t('backoffice.nav.plan'),
            href: plan(),
            icon: BadgeCheck,
            permission: 'billing.manage',
        },
    ]);

    return {
        main: [
            {
                title: t('backoffice.nav.dashboard'),
                href: dashboard(),
                icon: LayoutGrid,
            },
            ...(settings.length > 0
                ? [
                      {
                          title: t('backoffice.nav.settings'),
                          href: settings[0].href,
                          icon: Settings,
                          matches: settings.map((tab) => tab.href),
                      },
                  ]
                : []),
        ],
        products: visible([
            catalogue(t('backoffice.nav.all_products'), products(), List),
            catalogue(t('backoffice.nav.add_product'), newProduct(), Plus),
            catalogue(t('backoffice.nav.import'), productImport(), Upload),
            catalogue(t('backoffice.nav.categories'), categories(), FolderTree),
            catalogue(t('backoffice.nav.price_levels'), priceLevels(), Tags),
        ]),
        staff: visible([
            {
                title: t('backoffice.nav.employees'),
                href: employees(),
                icon: Users,
                permission: 'employees.manage',
                badge: navBadge(navCounts?.employees_without_pin, (count) =>
                    t('backoffice.nav.badge_no_pin', { count }),
                ),
            },
            {
                title: t('backoffice.nav.roles'),
                href: roles(),
                icon: ShieldCheck,
                permission: 'employees.manage',
            },
        ]),
        shops: visible([
            {
                title: t('backoffice.nav.shops'),
                href: shops(),
                icon: Store,
                permission: 'settings.manage',
            },
            {
                title: t('backoffice.nav.devices'),
                href: devices(),
                icon: Smartphone,
                permission: 'devices.manage',
                badge: navBadge(navCounts?.devices_not_synced, (count) =>
                    t('backoffice.nav.badge_not_synced', { count }),
                ),
            },
        ]),
        settings,
        activity: visible([
            {
                title: t('backoffice.nav.activity'),
                href: activityPage(),
                icon: History,
                permission: 'activity.view',
            },
        ]),
    };
}
