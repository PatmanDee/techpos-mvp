import { usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    BadgeCheck,
    Building2,
    Coins,
    CreditCard,
    FolderTree,
    LayoutGrid,
    Package,
    ShieldCheck,
    Smartphone,
    Store,
    Tags,
    Users,
} from 'lucide-react';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { dashboard } from '@/routes';
import { plan } from '@/routes/business';
import { index as categories } from '@/routes/business/categories';
import { index as currencies } from '@/routes/business/currencies';
import { edit as businessDetails } from '@/routes/business/details';
import { index as devices } from '@/routes/business/devices';
import { index as employees } from '@/routes/business/employees';
import { index as exchangeRates } from '@/routes/business/exchange-rates';
import { index as paymentMethods } from '@/routes/business/payment-methods';
import { index as priceLevels } from '@/routes/business/price-levels';
import { index as products } from '@/routes/business/products';
import { index as roles } from '@/routes/business/roles';
import { index as shops } from '@/routes/business/shops';
import type { NavItem } from '@/types';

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

/**
 * The back-office navigation, showing only the pages the person may open
 * in the current business (ADR 0014) and the modules its plan includes
 * (ADR 0016).
 */
export function useBusinessNavigation(): {
    main: NavItem[];
    catalogue: NavItem[];
    settings: NavItem[];
} {
    const { t } = useTrans();
    const { can } = usePermissions();
    const { auth } = usePage().props;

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

    const catalogue: Entry[] = [
        {
            title: t('backoffice.nav.products'),
            href: products(),
            icon: Package,
            permission: 'catalogue.manage',
            modules: CATALOGUE_MODULES,
        },
        {
            title: t('backoffice.nav.categories'),
            href: categories(),
            icon: FolderTree,
            permission: 'catalogue.manage',
            modules: CATALOGUE_MODULES,
        },
        {
            title: t('backoffice.nav.price_levels'),
            href: priceLevels(),
            icon: Tags,
            permission: 'catalogue.manage',
            modules: CATALOGUE_MODULES,
        },
    ];

    const settings: Entry[] = [
        {
            title: t('backoffice.nav.business'),
            href: businessDetails(),
            icon: Building2,
            permission: 'settings.manage',
        },
        {
            title: t('backoffice.nav.shops'),
            href: shops(),
            icon: Store,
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
            title: t('backoffice.nav.employees'),
            href: employees(),
            icon: Users,
            permission: 'employees.manage',
        },
        {
            title: t('backoffice.nav.roles'),
            href: roles(),
            icon: ShieldCheck,
            permission: 'employees.manage',
        },
        {
            title: t('backoffice.nav.devices'),
            href: devices(),
            icon: Smartphone,
            permission: 'devices.manage',
        },
        {
            title: t('backoffice.nav.plan'),
            href: plan(),
            icon: BadgeCheck,
            permission: 'billing.manage',
        },
    ];

    return {
        main: [
            {
                title: t('backoffice.nav.dashboard'),
                href: dashboard(),
                icon: LayoutGrid,
            },
        ],
        catalogue: visible(catalogue),
        settings: visible(settings),
    };
}
