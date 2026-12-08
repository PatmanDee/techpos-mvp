import { Link, usePage } from '@inertiajs/react';
import {
    Building,
    Landmark,
    Package,
    Percent,
    ScanBarcode,
} from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { BusinessSwitcher } from '@/components/business-switcher';
import { NavMain } from '@/components/nav-main';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
} from '@/components/ui/sidebar';
import { useBusinessNavigation } from '@/hooks/use-business-navigation';
import { useTrans } from '@/hooks/use-trans';
import { home } from '@/routes';
import { index as sharedCatalogue } from '@/routes/admin/catalogue';
import { index as clients } from '@/routes/admin/clients';
import { index as imttRates } from '@/routes/admin/imtt-rates';
import { index as plans } from '@/routes/admin/plans';
import { index as taxRates } from '@/routes/admin/tax-rates';

export function AppSidebar() {
    const { auth, name } = usePage().props;
    const { t } = useTrans();
    const { main, catalogue, settings } = useBusinessNavigation();

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader className="gap-3 px-3 pt-4">
                <Link
                    href={home()}
                    className="flex h-10 items-center gap-2.5 px-3 group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0"
                >
                    <AppLogoIcon className="size-7 shrink-0 fill-current text-primary" />
                    <span className="truncate text-[1.375rem] font-bold tracking-tight group-data-[collapsible=icon]:hidden">
                        {name}
                    </span>
                </Link>
                <BusinessSwitcher />
            </SidebarHeader>

            <SidebarContent>
                {auth.user.is_platform_operator && (
                    <NavMain
                        label={t('admin.nav.console')}
                        items={[
                            {
                                title: t('admin.nav.clients'),
                                href: clients(),
                                icon: Building,
                            },
                            {
                                title: t('admin.nav.plans'),
                                href: plans(),
                                icon: Package,
                            },
                            {
                                title: t('admin.nav.tax_rates'),
                                href: taxRates(),
                                icon: Percent,
                            },
                            {
                                title: t('admin.nav.imtt_rates'),
                                href: imttRates(),
                                icon: Landmark,
                            },
                            {
                                title: t('admin.nav.catalogue'),
                                href: sharedCatalogue(),
                                icon: ScanBarcode,
                            },
                        ]}
                    />
                )}
                {/* Before a business is chosen (onboarding, the chooser) there is nothing to navigate to. */}
                {auth.business && (
                    <>
                        <NavMain
                            label={t('backoffice.nav.overview')}
                            items={main}
                        />
                        {catalogue.length > 0 && (
                            <NavMain
                                label={t('backoffice.nav.catalogue')}
                                items={catalogue}
                            />
                        )}
                        {settings.length > 0 && (
                            <NavMain
                                label={t('backoffice.nav.settings')}
                                items={settings}
                            />
                        )}
                    </>
                )}
            </SidebarContent>
        </Sidebar>
    );
}
