import {
    BadgeCheck,
    Building2,
    Coins,
    LayoutGrid,
    ShieldCheck,
    Smartphone,
    Store,
    Users,
} from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { dashboard } from '@/routes';
import { edit as businessDetails } from '@/routes/business/details';
import { index as currencies } from '@/routes/business/currencies';
import { index as devices } from '@/routes/business/devices';
import { index as employees } from '@/routes/business/employees';
import { plan } from '@/routes/business';
import { index as roles } from '@/routes/business/roles';
import { index as shops } from '@/routes/business/shops';
import type { NavItem } from '@/types';

type Entry = NavItem & {
    permission: string;
    /** The module the page belongs to (ADR 0016); Core pages need none. */
    module?: string;
};

/**
 * The back-office navigation, showing only the pages the person may open
 * in the current business (ADR 0014) and the modules its plan includes
 * (ADR 0016).
 */
export function useBusinessNavigation(): {
    main: NavItem[];
    settings: NavItem[];
} {
    const { t } = useTrans();
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const hasModule = (module?: string): boolean =>
        module === undefined || auth.modules.includes(module);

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
        settings: settings
            .filter((item) => can(item.permission) && hasModule(item.module))
            .map(
                ({ permission: _permission, module: _module, ...item }) => item,
            ),
    };
}
